<?php

namespace App\Services;

use App\Models\Caja;
use App\Models\Cliente;
use App\Models\LoyaltyTransaction;
use App\Models\User;
use App\Models\Venta;
use App\Support\Cantidad;
use Illuminate\Support\Facades\DB;

/**
 * Devolución de piezas de una venta.
 *
 * Se guarda como una venta en NEGATIVO (folio D-…, `devolucion_de_id`) con la fecha en que
 * ocurre: cantidades, importes y pagos negativos. Así todo lo que suma ventas, partidas o pagos
 * (corte, reportes, metas, reparto) la resta en el día de la devolución, sin cambiar días pasados.
 * Lo que CUENTA ventas debe filtrar `whereNull('devolucion_de_id')`.
 */
class DevolucionService
{
    public function __construct(private CajaDineroService $dinero) {}

    /**
     * Cuánto se regresa por esas piezas, sin guardar nada. Los importes se calculan sobre lo
     * devuelto acumulado: devolver pieza por pieza suma exactamente lo mismo que todo junto.
     *
     * @param array<int, int|float> $cantidades piezas por id de partida
     */
    public function calcular(Venta $venta, array $cantidades): array
    {
        $this->exigirDevolvible($venta);
        $venta->loadMissing(['items', 'pagos', 'abonos', 'cliente']);
        $previas = Venta::where('devolucion_de_id', $venta->id)->with(['items', 'pagos'])->get();
        $itemsPrevios = $previas->flatMap->items;

        abort_if(array_diff(array_keys($cantidades), $venta->items->pluck('id')->all()), 422, 'Uno de los productos no es de esta venta.');

        $lineas = [];
        $sub = ['total' => 0.0, 'antes' => 0.0, 'despues' => 0.0];
        $piezas = ['total' => 0, 'antes' => 0, 'despues' => 0];
        foreach ($venta->items as $item) {
            $ya = Cantidad::num(-1 * $itemsPrevios->where('origen_item_id', $item->id)->sum('cantidad'), 5);
            $pide = Cantidad::num($cantidades[$item->id] ?? 0, 5);
            $quedan = Cantidad::num($item->cantidad - $ya, 5);
            // En pantalla se ven 3 decimales: 0.278 de una partida de 0.27778 es todo lo que queda.
            if ($pide !== $quedan && Cantidad::num($pide) === Cantidad::num($quedan)) {
                $pide = $quedan;
            }
            abort_if(is_float($pide) && ! Cantidad::esGranel($item->unidad) && ! is_float($item->cantidad), 422, "{$item->nombre_producto} se devuelve por pieza.");
            abort_if($pide > $quedan, 422, "De {$item->nombre_producto} solo se pueden devolver " . Cantidad::texto($quedan, $item->unidad) . '.');

            $importe = fn (int|float $n) => round((float) $item->subtotal * $n / ($item->cantidad ?: 1), 2);
            $antes = $importe($ya);
            $despues = $importe($ya + $pide);
            $sub['total'] += (float) $item->subtotal;
            $sub['antes'] += $antes;
            $sub['despues'] += $despues;
            $piezas['total'] += $item->cantidad;
            $piezas['antes'] += $ya;
            $piezas['despues'] += $ya + $pide;
            if ($pide > 0) {
                $lineas[] = ['item' => $item, 'cantidad' => $pide, 'subtotal' => round($despues - $antes, 2)];
            }
        }
        abort_if(! $lineas, 422, 'Elige qué piezas se devuelven.');

        // Parte de la venta ya devuelta, por importe (o por piezas si todo fue regalado).
        $parte = fn (string $k) => $sub['total'] > 0 ? $sub[$k] / $sub['total'] : $piezas[$k] / $piezas['total'];
        if (Cantidad::num($piezas['despues'], 5) === Cantidad::num($piezas['total'], 5)) {
            $sub['despues'] = $sub['total'];
        }
        // El total ya trae descuentos de venta y canje de puntos: se regresa lo que se pagó.
        $prorratear = fn (float $monto) => round(round($monto * $parte('despues'), 2) - round($monto * $parte('antes'), 2), 2);
        $monto = $prorratear((float) $venta->total);

        // Primero baja lo que el cliente todavía debe de esta venta; el resto se le regresa.
        $debe = (float) $venta->pagos->where('metodo', 'credito')->sum('monto')
            + (float) $previas->flatMap->pagos->where('metodo', 'credito')->sum('monto')
            - (float) $venta->abonos->sum('monto');
        $credito = round(max(0, min($monto, $debe, (float) ($venta->cliente?->saldo_credito ?? 0))), 2);

        // A la tarjeta no se regresa más de lo que se cobró con ella (ventas mixtas).
        $enTarjeta = round((float) $venta->pagos->where('metodo', 'tarjeta')->sum('monto')
            + ($venta->tipo_pago === 'anticipo' ? (float) $venta->pedido?->pagos()->where('metodo_pago', 'tarjeta')->sum('monto') : 0)
            + (float) $previas->flatMap->pagos->where('metodo', 'tarjeta')->sum('monto'), 2);

        $puntos = fn (int $n) => (int) floor($n * $parte('despues') + 1e-9) - (int) floor($n * $parte('antes') + 1e-9);

        return [
            'lineas'            => $lineas,
            'monto'             => $monto,
            'impuesto'          => $prorratear((float) $venta->impuesto),
            'credito'           => $credito,
            'reembolso'         => round($monto - $credito, 2),
            'puntos_quitar'     => $venta->cliente ? $puntos((int) $venta->puntos_ganados) : 0,
            'puntos_regresar'   => $venta->cliente ? $puntos((int) $venta->puntos_canjeados) : 0,
            'puede_tarjeta'     => $enTarjeta > 0 && $enTarjeta >= round($monto - $credito, 2),
        ];
    }

    /**
     * @param array $datos items [{id, cantidad, regresar_stock}], metodo, motivo, cambio
     */
    public function registrar(Venta $venta, array $datos, User $user, ?int $sucursalId): Venta
    {
        return DB::transaction(function () use ($venta, $datos, $user, $sucursalId) {
            // Bloqueada: dos personas no devuelven la misma pieza.
            $venta = Venta::lockForUpdate()->findOrFail($venta->id);
            abort_if($sucursalId && $venta->sucursal_id && $venta->sucursal_id !== $sucursalId, 422, 'Esta venta es de otra sucursal.');
            $cliente = $venta->cliente_id ? Cliente::lockForUpdate()->find($venta->cliente_id) : null;
            $venta->setRelation('cliente', $cliente);

            $pedidos = collect($datos['items'])->keyBy('id');
            $calculo = $this->calcular($venta, $pedidos->map(fn ($i) => $i['cantidad'])->all());
            $motivo = trim((string) ($datos['motivo'] ?? '')) ?: null;
            $esCambio = (bool) ($datos['cambio'] ?? false);
            // En un cambio el dinero se usa en la venta nueva: queda como efectivo a favor.
            $metodo = $esCambio ? 'efectivo' : $datos['metodo'];
            abort_if($metodo === 'tarjeta' && $calculo['reembolso'] > 0 && ! $calculo['puede_tarjeta'], 422, 'No se cobró tanto con tarjeta. Regrésalo en efectivo.');

            $caja = $this->dinero->cajaAbierta($user, $sucursalId);
            if ($calculo['reembolso'] > 0 && $metodo === 'efectivo') {
                abort_if(! $caja, 422, 'Abre caja para regresar efectivo.');
                $caja = Caja::lockForUpdate()->findOrFail($caja->id);
                abort_if($caja->estado !== 'abierta', 422, 'Abre caja para regresar efectivo.');
                $hay = $this->dinero->resumenCaja($caja)['efectivo_esperado'];
                abort_if(! $esCambio && $calculo['reembolso'] > $hay, 422, 'No alcanza: en la caja hay $' . number_format($hay, 2) . '.');
            }

            $pagos = array_filter([$metodo => $calculo['reembolso'], 'credito' => $calculo['credito']], fn ($m) => $m > 0);
            $devolucion = Venta::create([
                'devolucion_de_id' => $venta->id,
                'user_id'          => $user->id,
                'caja_id'          => $caja?->id,
                'sucursal_id'      => $venta->sucursal_id,
                'cliente_id'       => $venta->cliente_id,
                'subtotal'         => -1 * array_sum(array_column($calculo['lineas'], 'subtotal')),
                'descuento'        => 0,
                'impuesto'         => -1 * $calculo['impuesto'],
                'total'            => -1 * $calculo['monto'],
                'tipo_pago'        => count($pagos) > 1 ? 'mixto' : (array_key_first($pagos) ?? 'efectivo'),
                'estado'           => 'completada',
                'notas'            => $motivo,
                'stock_descontado' => $venta->stock_descontado,
            ]);

            foreach ($calculo['lineas'] as $linea) {
                $item = $linea['item'];
                $devolucion->items()->create([
                    'origen_item_id'  => $item->id,
                    'producto_id'     => $item->producto_id,
                    'nombre_producto' => $item->nombre_producto,
                    'precio_unitario' => $item->precio_unitario,
                    'costo_unitario'  => $item->costo_unitario,
                    'cantidad'        => -1 * $linea['cantidad'],
                    'unidad'          => $item->unidad,
                    'descuento'       => 0,
                    'subtotal'        => -1 * $linea['subtotal'],
                    'promocion_id'    => $item->promocion_id,
                    'promocion'       => $item->promocion,
                    'componentes'     => $item->componentes,
                ]);

                $regresa = $venta->stock_descontado && ($pedidos[$item->id]['regresar_stock'] ?? true);
                foreach ($regresa ? KitService::piezasDe($item) : [] as [$pieza, $porUnidad, $costoPieza]) {
                    InventarioService::con(
                        ['tipo' => 'devolucion', 'referencia' => $devolucion->folio, 'venta_id' => $devolucion->id, 'costo_unitario' => $costoPieza,
                            'nota' => "Devolución de {$venta->folio}" . ($motivo ? ": {$motivo}" : '')],
                        fn () => $pieza->increment('stock', Cantidad::num($linea['cantidad'] * $porUnidad))
                    );
                }
            }

            foreach ($pagos as $m => $monto) {
                $devolucion->pagos()->create(['metodo' => $m, 'monto' => -1 * $monto, 'cambio' => 0]);
                // num_transacciones no cambia: la venta original sí ocurrió.
                $caja?->decrement("total_{$m}", $monto);
            }
            $caja?->decrement('total_ventas', $calculo['monto']);

            if ($cliente) {
                if ($calculo['credito'] > 0) {
                    $cliente->decrement('saldo_credito', $calculo['credito']);
                }
                $this->ajustarPuntos($cliente, $devolucion, $calculo, $venta->folio, $user);
            }

            return $devolucion->load(['user', 'cliente', 'items.producto', 'pagos', 'devolucionDe:id,folio']);
        });
    }

    private function ajustarPuntos(Cliente $cliente, Venta $devolucion, array $calculo, string $folio, User $user): void
    {
        if (! $calculo['puntos_quitar'] && ! $calculo['puntos_regresar']) {
            return;
        }
        $neto = $calculo['puntos_regresar'] - $calculo['puntos_quitar'];
        // Nunca negativo: puede haber gastado ya los puntos que ganó.
        $cliente->update([
            'points_balance'  => max(0, $cliente->points_balance + $neto),
            'lifetime_points' => max(0, $cliente->lifetime_points - $calculo['puntos_quitar']),
        ]);
        LoyaltyTransaction::create([
            'empresa_id'  => $cliente->empresa_id,
            'cliente_id'  => $cliente->id,
            'venta_id'    => $devolucion->id,
            'sucursal_id' => $devolucion->sucursal_id,
            'type'        => 'adjusted',
            'points'      => $neto,
            'descripcion' => "Devolución {$devolucion->folio} de venta {$folio}",
            'created_by'  => $user->id,
        ]);
    }

    private function exigirDevolvible(Venta $venta): void
    {
        abort_if($venta->devolucion_de_id !== null, 422, 'Esto ya es una devolución.');
        abort_if($venta->estado === 'cancelada', 422, 'Esta venta está cancelada.');
        // Las ventas creadas desde una cotización no registran cobro ni deuda: no hay qué regresar.
        abort_if($venta->pagos()->doesntExist(), 422, 'Esta venta no tiene un cobro registrado. Cancélala completa.');
        abort_if($venta->cfdi_status === 'en_proceso', 422, 'La factura de esta venta se está timbrando. Intenta en unos minutos.');
        abort_if($venta->cfdi_uuid && $venta->cfdi_status !== 'cancelado', 422,
            'Esta venta está facturada. Cancela primero la factura; después de la devolución puedes facturar lo que quedó.');
    }
}
