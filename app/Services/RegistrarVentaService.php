<?php

namespace App\Services;

use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Support\Fechas;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Registra una venta. Lo usan el POS (VentaController@store) y el cobro con terminal
 * (MercadoPagoService), que la registra desde el webhook sin sesión de usuario: por eso
 * no depende del request. Requiere `tenant_id` en el contenedor.
 */
class RegistrarVentaService
{
    public static function reglas(): array
    {
        return [
            'tipo_pago' => ['required', Rule::in(['efectivo', 'tarjeta', 'credito', 'mixto'])],
            'cliente_id' => ['nullable', 'exists:clientes,id'],
            'subtotal' => ['nullable', 'numeric', 'min:0'],
            'descuento' => ['nullable', 'numeric', 'min:0'],
            'impuesto' => ['nullable', 'numeric', 'min:0'],
            'total' => ['nullable', 'numeric', 'min:0'],
            'notas' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            // Venta libre: renglón sin producto del catálogo (nombre + precio), no mueve inventario.
            'items.*.producto_id' => ['nullable', 'required_without:items.*.nombre', 'exists:productos,id'],
            'items.*.nombre' => ['nullable', 'string', 'max:150'],
            'items.*.costo_unitario' => ['nullable', 'numeric', 'min:0'],
            'items.*.cantidad' => ['required', 'integer', 'min:1'],
            'items.*.precio_unitario' => ['nullable', 'numeric', 'min:0'],
            'items.*.descuento' => ['nullable', 'numeric', 'min:0'],
            'pagos' => ['nullable', 'array'],
            'pagos.*.metodo' => ['required_with:pagos', Rule::in(['efectivo', 'tarjeta', 'credito'])],
            'pagos.*.monto' => ['required_with:pagos', 'numeric', 'min:0'],
            'pagos.*.cambio' => ['nullable', 'numeric', 'min:0'],
            'pagos.*.referencia' => ['nullable', 'string', 'max:255'],
            'puntos_canjeados' => ['nullable', 'integer', 'min:0'],
            // Venta de un día anterior (libreta): no usa caja y queda en su día.
            'fecha_venta' => ['nullable', 'date_format:Y-m-d'],
            'descontar_stock' => ['nullable', 'boolean'],
        ];
    }

    public static function cajaAbierta(User $user): ?Caja
    {
        return Caja::where('user_id', $user->id)->where('estado', 'abierta')->latest('abierta_at')->first();
    }

    /** Falla con abort(422) si falta stock, crédito o puntos. No dispara VentaCompletada: eso toca a quien llama. */
    public function registrar(array $data, User $user, ?Caja $caja, ?int $sucursalId, ?string $fechaVenta = null, bool $descontarStock = true): Venta
    {
        return DB::transaction(function () use ($data, $user, $caja, $sucursalId, $fechaVenta, $descontarStock) {
            $items = collect($data['items'])->map(function ($item) use ($descontarStock) {
                $cantidad = (int) $item['cantidad'];

                if (empty($item['producto_id'])) {
                    $nombre = trim((string) ($item['nombre'] ?? ''));
                    if ($nombre === '' || !isset($item['precio_unitario'])) {
                        abort(422, 'La venta libre necesita nombre y precio.');
                    }
                    $precio = (float) $item['precio_unitario'];
                    $descuento = (float) ($item['descuento'] ?? 0);

                    return ['producto' => null, 'nombre' => $nombre, 'costo' => (float) ($item['costo_unitario'] ?? 0),
                        'cantidad' => $cantidad, 'precio' => $precio, 'descuento' => $descuento,
                        'subtotal' => max(0, ($precio * $cantidad) - $descuento)];
                }

                $producto = Producto::lockForUpdate()->findOrFail($item['producto_id']);

                if ($descontarStock && $producto->control_stock && $producto->stock < $cantidad) {
                    abort(422, "Stock insuficiente para {$producto->nombre}");
                }

                $precio = (float) ($item['precio_unitario'] ?? $producto->precio);
                $descuento = (float) ($item['descuento'] ?? 0);
                $subtotal = max(0, ($precio * $cantidad) - $descuento);

                return ['producto' => $producto, 'nombre' => $producto->nombre, 'costo' => (float) ($producto->precio_compra ?? 0)]
                    + compact('cantidad', 'precio', 'descuento', 'subtotal');
            });

            $subtotal = $items->sum('subtotal');
            $descuento = (float) ($data['descuento'] ?? 0);
            $impuesto = (float) ($data['impuesto'] ?? 0);
            $total = (float) ($data['total'] ?? max(0, $subtotal - $descuento + $impuesto));

            $cliente = null;
            if ($data['cliente_id'] ?? null) {
                $cliente = Cliente::lockForUpdate()->findOrFail($data['cliente_id']);
            }

            $loyalty = app(LoyaltyService::class);
            $loyaltyConfig = $loyalty->config((int) app('tenant_id'));

            $puntosCanjeados = (int) ($data['puntos_canjeados'] ?? 0);
            $descuentoPuntos = 0.0;
            if ($puntosCanjeados > 0) {
                if (!$cliente) {
                    abort(422, 'Selecciona un cliente para canjear puntos.');
                }

                // Con canje, el total lo calcula el servidor desde las partidas: versiones
                // anteriores del POS (app desktop, ventas offline en cola) mandaban `total`
                // y `descuento` ya con los puntos restados y se descontaban dos veces.
                $baseSinPuntos   = max(0, round($subtotal + $impuesto, 2));
                $descuento       = round((float) $items->sum('descuento'), 2);
                $descuentoPuntos = min($baseSinPuntos, $loyalty->calcularDescuentoPuntos($loyaltyConfig, $cliente, $puntosCanjeados));
                $total           = max(0, round($baseSinPuntos - $descuentoPuntos, 2));
            }

            if ($data['tipo_pago'] === 'credito' && $cliente) {
                $disponible = (float) $cliente->limite_credito - (float) $cliente->saldo_credito;
                if ($total > $disponible) {
                    abort(422, "Crédito insuficiente. Disponible: $" . number_format($disponible, 2) . ", Requerido: $" . number_format($total, 2));
                }
            }

            $venta = new Venta([
                'user_id'     => $user->id,
                'caja_id'     => $caja?->id,
                'sucursal_id' => $sucursalId,
                'cliente_id'  => $data['cliente_id'] ?? null,
                'subtotal'    => $subtotal,
                'descuento'   => $descuento + $descuentoPuntos,
                'impuesto'    => $impuesto,
                'total'       => $total,
                'tipo_pago'   => $data['tipo_pago'],
                'estado'      => 'completada',
                'notas'       => $data['notas'] ?? null,
                'capturada_at'     => $fechaVenta ? now() : null,
                'stock_descontado' => $descontarStock,
            ]);
            if ($fechaVenta) {
                // Mediodía del negocio: no se sabe la hora y así cae en su día en reportes y cortes.
                $venta->created_at = Fechas::inicioDia($fechaVenta)->addHours(12);
            }
            $venta->save();

            foreach ($items as $item) {
                $venta->items()->create([
                    'producto_id' => $item['producto']?->id,
                    'nombre_producto' => $item['nombre'],
                    'precio_unitario' => $item['precio'],
                    'costo_unitario' => $item['costo'],
                    'cantidad' => $item['cantidad'],
                    'descuento' => $item['descuento'],
                    'subtotal' => $item['subtotal'],
                ]);

                if ($descontarStock && $item['producto']?->control_stock) {
                    InventarioService::con(
                        ['tipo' => 'venta', 'referencia' => $venta->folio, 'venta_id' => $venta->id, 'costo_unitario' => $item['producto']->precio_compra,
                            'nota' => $fechaVenta ? 'Venta del ' . date('d/m/Y', strtotime($fechaVenta)) . ' capturada después' : null],
                        fn () => $item['producto']->decrement('stock', $item['cantidad'])
                    );
                }
            }

            $pagos = $data['pagos'] ?? [[
                'metodo' => $data['tipo_pago'] === 'mixto' ? 'efectivo' : $data['tipo_pago'],
                'monto' => $total,
                'cambio' => 0,
            ]];

            foreach ($pagos as $pago) {
                $venta->pagos()->create([
                    'metodo' => $pago['metodo'],
                    'monto' => $pago['monto'],
                    'cambio' => $pago['cambio'] ?? 0,
                    'referencia' => $pago['referencia'] ?? null,
                ]);
            }

            if ($data['tipo_pago'] === 'credito' && $cliente) {
                $cliente->increment('saldo_credito', $total);
            }

            $puntosGanados = 0;
            if ($cliente) {
                if ($puntosCanjeados > 0) {
                    $loyalty->aplicarCanje($cliente, $venta, $puntosCanjeados, $descuentoPuntos, $sucursalId, $user->id);
                }

                $puntosGanados = $loyalty->calcularPuntosGanados($loyaltyConfig, $total, $items);
                if ($puntosGanados > 0) {
                    $loyalty->registrarGanados($loyaltyConfig, $cliente, $venta, $puntosGanados, $sucursalId, $user->id);
                }
            }

            $venta->update(['puntos_ganados' => $puntosGanados, 'puntos_canjeados' => $puntosCanjeados]);

            if ($caja) {
                self::actualizarCaja($caja, $data['tipo_pago'], $total);
            }

            return $venta->load(['user', 'cliente', 'items.producto', 'pagos']);
        });
    }

    public static function actualizarCaja(Caja $caja, string $tipoPago, float $total): void
    {
        $campo = match ($tipoPago) {
            'tarjeta' => 'total_tarjeta',
            'credito' => 'total_credito',
            default => 'total_efectivo',
        };

        $caja->increment($campo, $total);
        $caja->increment('total_ventas', $total);
        $caja->increment('num_transacciones', $total >= 0 ? 1 : -1);
    }
}
