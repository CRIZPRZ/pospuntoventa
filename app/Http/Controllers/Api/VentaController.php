<?php

namespace App\Http\Controllers\Api;

use App\Support\Cantidad;
use App\Support\Fechas;
use App\Models\Cliente;
use App\Models\Caja;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Venta;
use App\Http\Controllers\Controller;
use App\Services\DevolucionService;
use App\Services\InventarioService;
use App\Services\KitService;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Events\VentaCompletada;
use App\Models\WhatsAppConfig;
use App\Services\WhatsAppService;
use App\Services\VentaTicketWhatsAppMessage;
use App\Services\LoyaltyService;
use Illuminate\Validation\Rule;

class VentaController extends Controller
{
    use ScopesBySucursal;
    public function index(Request $request)
    {
        $query = $this->applySucursalScope(
            Venta::with(['user', 'cliente', 'canceladoPor', 'devolucionDe:id,folio'])->withCount('items')->withSum('devoluciones', 'total')->latest()->latest('id')
        );

        if ($request->filled('q')) {
            $search = $request->string('q');
            $query->where(function ($q) use ($search) {
                $q->where('folio', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('fecha_inicio')) {
            $query->where('created_at', '>=', Fechas::inicioDia($request->fecha_inicio));
        }

        if ($request->filled('fecha_fin')) {
            $query->where('created_at', '<=', Fechas::finDia($request->fecha_fin));
        }

        if ($request->filled('tipo_pago')) {
            $query->where('tipo_pago', $request->tipo_pago);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('estado')) {
            $query->where('estado', $request->estado);
        }

        if ($request->boolean('tiene_cfdi')) {
            $query->whereNotNull('cfdi_uuid');
        }

        if ($request->filled('cfdi_status')) {
            $query->where('cfdi_status', $request->cfdi_status);
        }

        // Totales de TODO el filtro (no solo de la página), sin ventas canceladas.
        $resumen = $query->clone()->toBase()->where('estado', '!=', 'cancelada')
            ->reorder()->select([])->selectRaw('COUNT(CASE WHEN devolucion_de_id IS NULL THEN 1 END) as ventas, COALESCE(SUM(total), 0) as monto')->first();

        return response()->json($query->paginate($request->integer('per_page', 50))->toArray() + [
            'resumen' => ['ventas' => (int) $resumen->ventas, 'monto' => round((float) $resumen->monto, 2)],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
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
            'items.*.cantidad' => ['required', 'numeric', 'gt:0', 'max:9999999'], // con fracción solo a granel
            'items.*.precio_unitario' => ['nullable', 'numeric', 'min:0'],
            'items.*.descuento' => ['nullable', 'numeric', 'min:0'],
            // Promoción que aplicó el POS (su ahorro ya viene en `descuento`). Si ya no existe se ignora: puede ser una venta sin conexión.
            'items.*.promocion_id' => ['nullable', 'integer'],
            'pagos' => ['nullable', 'array'],
            'pagos.*.metodo' => ['required_with:pagos', Rule::in(['efectivo', 'tarjeta', 'credito'])],
            'pagos.*.monto' => ['required_with:pagos', 'numeric', 'min:0'],
            'pagos.*.cambio' => ['nullable', 'numeric', 'min:0'],
            'pagos.*.referencia' => ['nullable', 'string', 'max:255'],
            'puntos_canjeados' => ['nullable', 'integer', 'min:0'],
            // Venta de un día anterior (libreta): no usa caja y queda en su día.
            'fecha_venta' => ['nullable', 'date_format:Y-m-d'],
            'descontar_stock' => ['nullable', 'boolean'],
            // La misma en cada reintento del mismo cobro (ver `ventaRepetida`).
            'clave' => ['nullable', 'string', 'max:64'],
        ]);

        // Antes de validar caja o existencias: ya se cobró, aunque la respuesta no haya llegado al POS.
        if ($repetida = $this->ventaRepetida($data['clave'] ?? null)) {
            return $repetida;
        }

        $fechaVenta = $data['fecha_venta'] ?? null;
        $descontarStock = true;
        if ($fechaVenta) {
            if (! $request->user()->can('ventas dia anterior')) {
                return response()->json(['message' => 'No tienes permiso para registrar ventas de días anteriores.'], 403);
            }
            if ($fechaVenta >= Fechas::hoy()) {
                return response()->json(['message' => 'Elige un día anterior a hoy.'], 422);
            }
            if ($fechaVenta < now(Fechas::tz())->subYear()->toDateString()) {
                return response()->json(['message' => 'Solo se pueden registrar ventas de hasta un año atrás.'], 422);
            }
            $descontarStock = (bool) ($data['descontar_stock'] ?? true);
        }

        if ($data['tipo_pago'] === 'credito' && empty($data['cliente_id'])) {
            return response()->json(['message' => 'Selecciona un cliente para ventas a crédito'], 422);
        }

        $caja = $fechaVenta ? null : Caja::where('user_id', $request->user()->id)
            ->where('estado', 'abierta')
            ->latest('abierta_at')
            ->first();

        if (! $caja && ! $fechaVenta) {
            return response()->json(['message' => 'Debes abrir caja antes de vender'], 422);
        }

        try {
            $venta = DB::transaction(function () use ($request, $data, $caja, $fechaVenta, $descontarStock) {
                $promociones = Promocion::whereIn('id', array_filter(array_column($data['items'], 'promocion_id')))->pluck('nombre', 'id');
                $items = collect($data['items'])->map(function ($item) use ($descontarStock, $promociones) {
                    if (empty($item['producto_id'])) {
                        $cantidad = (int) $item['cantidad'];
                        abort_if($cantidad != $item['cantidad'], 422, 'En una venta libre la cantidad debe ser un número entero.');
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
                    $cantidad = Cantidad::exigir($producto, $item['cantidad'], 5);

                    // Lo que sale del inventario: el producto, o las piezas si es un kit.
                    $componentes = null;
                    $costo = (float) ($producto->precio_compra ?? 0);
                    $piezas = [[$producto, $cantidad, $costo]];
                    if ($producto->es_kit) {
                        $partes = $producto->piezasKit()->lockForUpdate()->get();
                        abort_if($partes->isEmpty() || $partes->contains(fn ($p) => $p->trashed()), 422, "Al kit {$producto->nombre} le falta un producto. Edítalo antes de venderlo.");
                        $piezas = $partes->map(fn ($p) => [$p, $p->pivot->cantidad * $cantidad, (float) $p->precio_compra])->all();
                        $componentes = $partes->map(fn ($p) => ['producto_id' => $p->id, 'nombre' => $p->nombre, 'cantidad' => (int) $p->pivot->cantidad, 'costo' => (float) $p->precio_compra])->values()->all();
                        $costo = round(array_sum(array_map(fn ($c) => $c['cantidad'] * $c['costo'], $componentes)), 2);
                    }
                    $piezas = array_filter($piezas, fn ($x) => $x[0]->control_stock);

                    $precio = (float) ($item['precio_unitario'] ?? $producto->precio);
                    $descuento = (float) ($item['descuento'] ?? 0);
                    $subtotal = max(0, round($precio * $cantidad - $descuento, 2));

                    return ['producto' => $producto, 'nombre' => $producto->nombre, 'costo' => $costo, 'piezas' => $piezas, 'componentes' => $componentes,
                        'promocion_id' => isset($promociones[$item['promocion_id'] ?? 0]) ? $item['promocion_id'] : null,
                        'promocion' => $promociones[$item['promocion_id'] ?? 0] ?? null]
                        + compact('cantidad', 'precio', 'descuento', 'subtotal');
                });

                // Se suma lo que pide toda la venta: el mismo producto puede ir suelto y dentro de un kit.
                if ($descontarStock) {
                    foreach ($items->flatMap(fn ($i) => $i['piezas'] ?? [])->groupBy(fn ($x) => $x[0]->id) as $grupo) {
                        $p = $grupo[0][0];
                        abort_if($p->stock < Cantidad::num($grupo->sum(1)), 422, "Stock insuficiente para {$p->nombre}");
                    }
                }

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
                    'user_id'     => $request->user()->id,
                    'caja_id'     => $caja?->id,
                    'sucursal_id' => $this->sucursalId(),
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
                    'clave_local' => $data['clave'] ?? null,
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
                        'unidad' => Cantidad::esGranel($item['producto']?->unidad) ? $item['producto']->unidad : null,
                        'descuento' => $item['descuento'],
                        'subtotal' => $item['subtotal'],
                        'promocion_id' => $item['promocion_id'] ?? null,
                        'promocion' => $item['promocion'] ?? null,
                        'componentes' => $item['componentes'] ?? null,
                    ]);

                    $nota = implode(' · ', array_filter([
                        empty($item['componentes']) ? null : "En el kit {$item['nombre']}",
                        $fechaVenta ? 'Venta del ' . date('d/m/Y', strtotime($fechaVenta)) . ' capturada después' : null,
                    ])) ?: null;
                    foreach ($descontarStock ? ($item['piezas'] ?? []) : [] as [$pieza, $salen, $costoPieza]) {
                        InventarioService::con(
                            ['tipo' => 'venta', 'referencia' => $venta->folio, 'venta_id' => $venta->id, 'costo_unitario' => $costoPieza, 'nota' => $nota],
                            fn () => $pieza->decrement('stock', Cantidad::num($salen))
                        );
                    }
                }

                if ($data['tipo_pago'] === 'mixto') {
                    $data['pagos'] = $this->pagosMixtos($data['pagos'] ?? [], $total);
                }

                $pagos = $data['pagos'] ?? [[
                    'metodo' => $data['tipo_pago'],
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
                        $loyalty->aplicarCanje($cliente, $venta, $puntosCanjeados, $descuentoPuntos, $this->sucursalId(), $request->user()->id);
                    }

                    $puntosGanados = $loyalty->calcularPuntosGanados($loyaltyConfig, $total, $items);
                    if ($puntosGanados > 0) {
                        $loyalty->registrarGanados($loyaltyConfig, $cliente, $venta, $puntosGanados, $this->sucursalId(), $request->user()->id);
                    }
                }

                $venta->update(['puntos_ganados' => $puntosGanados, 'puntos_canjeados' => $puntosCanjeados]);

                if ($caja) {
                    $this->actualizarCaja($caja, $venta, 1);
                }

                return $venta->load(['user', 'cliente', 'items.producto', 'pagos']);
            });
        } catch (\Throwable $e) {
            // El primer envío seguía en curso cuando llegó el reintento: choca la clave, o ya no hay existencias
            // porque ese mismo cobro se las llevó.
            return $this->ventaRepetida($data['clave'] ?? null) ?? throw $e;
        }

        // Solo sincroniza existencias con Mercado Libre: sin descuento no hay nada que mandar.
        if ($descontarStock) {
            VentaCompletada::dispatch($venta);
        }

        return response()->json($venta, 201);
    }

    /** La venta que ya se registró con esa clave, o null. */
    private function ventaRepetida(?string $clave)
    {
        $venta = $clave ? Venta::withTrashed()->where('clave_local', $clave)->first() : null;

        return $venta ? response()->json($venta->load(['user', 'cliente', 'items.producto', 'pagos'])) : null;
    }

    public function show(Venta $venta)
    {
        return response()->json($venta->load([
            'user', 'cliente', 'items.producto', 'pagos', 'abonos', 'canceladoPor', 'devolucionDe:id,folio', 'devoluciones',
            'items' => fn ($q) => $q->withSum('devueltos', 'cantidad'),
        ]));
    }

    /** Cuánto se regresaría por esas piezas; no guarda nada. */
    public function devolucionPrevia(Venta $venta, Request $request, DevolucionService $devoluciones)
    {
        $data = $this->validarDevolucion($request);
        $calculo = $devoluciones->calcular($venta, collect($data['items'])->pluck('cantidad', 'id')->all());
        unset($calculo['lineas']);

        return response()->json($calculo);
    }

    /** Devuelve piezas de una venta (ver DevolucionService). */
    public function devolver(Venta $venta, Request $request, DevolucionService $devoluciones)
    {
        $data = $this->validarDevolucion($request);
        $devolucion = $devoluciones->registrar($venta, $data + ['metodo' => 'efectivo'], $request->user(), $this->sucursalId());

        // Existencias de Mercado Libre.
        VentaCompletada::dispatch($devolucion);

        return response()->json($devolucion, 201);
    }

    private function validarDevolucion(Request $request): array
    {
        return $request->validate([
            'items'                  => ['required', 'array', 'min:1'],
            'items.*.id'             => ['required', 'integer', 'distinct'],
            'items.*.cantidad'       => ['required', 'numeric', 'gt:0'],
            'items.*.regresar_stock' => ['nullable', 'boolean'],
            'metodo'                 => ['nullable', Rule::in(['efectivo', 'tarjeta'])],
            'motivo'                 => ['nullable', 'string', 'max:255'],
            // Cambio por otro producto: el dinero queda a favor para la venta nueva.
            'cambio'                 => ['nullable', 'boolean'],
        ]);
    }

    public function cancelar(Venta $venta, Request $request)
    {
        if ($venta->estado === 'cancelada') {
            return response()->json(['message' => 'La venta ya está cancelada'], 422);
        }
        if ($venta->devolucion_de_id) {
            return response()->json(['message' => 'Una devolución no se puede cancelar. Si fue un error, vuelve a cobrar las piezas.'], 422);
        }
        if ($venta->devoluciones()->exists()) {
            return response()->json(['message' => 'Esta venta ya tiene devoluciones. Devuelve las piezas que faltan en vez de cancelarla.'], 422);
        }

        // Antes de tocar el CFDI: si ya la abonó, no se cancela.
        $this->deudaPorQuitar($venta, $venta->cliente);

        // Venta facturada: primero se cancela el CFDI (motivo 03, la operación no se llevó a
        // cabo). Si el PAC/SAT no lo acepta, la venta NO se cancela, para no dejar un CFDI
        // vigente de una venta cancelada.
        $cfdiStatus = null;
        if ($venta->cfdi_uuid && $venta->cfdi_pac_id && ! in_array($venta->cfdi_status, ['cancelado', 'cancellation_requested'], true)) {
            try {
                $cfdiStatus = app(FacturacionController::class)->cancelarCfdiDeVenta($venta, '03');
            } catch (\Exception $e) {
                return response()->json(['message' => 'No se pudo cancelar el CFDI, la venta no se canceló: ' . $e->getMessage()], 422);
            }
        }

        $venta = DB::transaction(function () use ($venta, $request) {
            // Bloqueada: dos clics no regresan dos veces las existencias ni la deuda.
            $venta = Venta::lockForUpdate()->findOrFail($venta->id);
            abort_if($venta->estado === 'cancelada', 422, 'La venta ya está cancelada');
            $venta->load(['items.producto', 'caja', 'cliente']);

            foreach ($venta->items as $item) {
                foreach ($venta->stock_descontado ? KitService::piezasDe($item) : [] as [$pieza, $porUnidad, $costoPieza]) {
                    InventarioService::con(
                        ['tipo' => 'cancelacion', 'referencia' => $venta->folio, 'venta_id' => $venta->id, 'costo_unitario' => $costoPieza, 'nota' => $request->input('motivo')],
                        fn () => $pieza->increment('stock', Cantidad::num($item->cantidad * $porUnidad))
                    );
                }
            }

            $deudor = $venta->cliente_id ? Cliente::lockForUpdate()->find($venta->cliente_id) : null;
            if (($deuda = $this->deudaPorQuitar($venta, $deudor)) > 0) {
                $deudor->decrement('saldo_credito', $deuda);
            }

            if ($venta->caja) {
                $this->actualizarCaja($venta->caja, $venta, -1);
            }

            if ($venta->cliente && ($venta->puntos_ganados > 0 || $venta->puntos_canjeados > 0)) {
                $cliente = Cliente::lockForUpdate()->findOrFail($venta->cliente->id);
                $neto = $venta->puntos_ganados - $venta->puntos_canjeados;

                if ($neto !== 0) {
                    $cliente->update(['points_balance' => max(0, $cliente->points_balance - $neto)]);
                }
                if ($venta->puntos_ganados > 0) {
                    $cliente->update(['lifetime_points' => max(0, $cliente->lifetime_points - $venta->puntos_ganados)]);
                }

                \App\Models\LoyaltyTransaction::create([
                    'empresa_id'  => $cliente->empresa_id,
                    'cliente_id'  => $cliente->id,
                    'venta_id'    => $venta->id,
                    'sucursal_id' => $venta->sucursal_id,
                    'type'        => 'adjusted',
                    'points'      => -$neto,
                    'descripcion' => 'Reverso por cancelación de venta ' . $venta->folio,
                    'created_by'  => $request->user()->id,
                ]);
            }

            $venta->update(['estado' => 'cancelada', 'cancelada_por' => $request->user()->id, 'cancelada_at' => now()]);

            return $venta->fresh(['user', 'canceladoPor', 'items.producto', 'pagos']);
        });

        return response()->json($venta);
    }

    public function ticket(Venta $venta)
    {
        return response()->json($venta->load(['user', 'cliente', 'items.producto', 'pagos', 'canceladoPor', 'devolucionDe:id,folio']));
    }

    public function enviarWhatsApp(Request $request, Venta $venta)
    {
        if ($venta->devolucion_de_id) {
            return response()->json(['message' => 'Las devoluciones no se envían por WhatsApp.'], 422);
        }

        $data = $request->validate([
            'cliente_id' => ['nullable', 'integer'],
            'telefono'   => ['nullable', 'string', 'max:30'],
        ]);

        $venta->load(['items', 'cliente']);

        $telefono = null;
        $cliente = $venta->cliente;

        if (!empty($data['cliente_id'])) {
            $cliente = Cliente::query()->find($data['cliente_id']);
            if (!$cliente) {
                return response()->json(['message' => 'El cliente no pertenece a tu empresa.'], 422);
            }
        }

        if (!empty($data['telefono'])) {
            $telefono = $data['telefono'];
        } elseif ($cliente) {
            $telefono = $cliente?->telefono;
        }

        if (!empty($data['telefono'])) {
            if ($cliente) {
                $cliente->update(['telefono' => $telefono]);
            } elseif ($venta->cliente_id) {
                Cliente::query()
                    ->where('id', $venta->cliente_id)
                    ->update(['telefono' => $telefono]);
            }
        }

        if (!$telefono) {
            return response()->json(['message' => 'No se encontró número de teléfono para enviar el ticket.'], 422);
        }

        if (strlen(preg_replace('/\D+/', '', $telefono) ?? '') < 10) {
            return response()->json(['message' => 'El número de WhatsApp del cliente está incompleto. Corrígelo antes de enviar el ticket.'], 422);
        }

        $svc = app(WhatsAppService::class);
        $sucursalId = $venta->sucursal_id ? (int) $venta->sucursal_id : null;

        if (!$svc->isFeatureEnabled((int) $venta->empresa_id, $sucursalId, 'auto_send_ticket')) {
            return response()->json(['message' => 'El envío de tickets por WhatsApp está desactivado en Configuración.'], 422);
        }

        $publicConfig = $svc->resolvePublicConfig((int) $venta->empresa_id, $sucursalId);
        $technicalConfig = $svc->resolveTechnicalConfig((int) $venta->empresa_id, $sucursalId);

        if (!$svc->isConnected($technicalConfig)) {
            $message = in_array($technicalConfig?->provider, ['baileys', 'whatsapp_web'], true)
                ? 'La sesión de WhatsApp se desconectó. Vuelve a conectar con QR antes de enviar tickets.'
                : 'WhatsApp no está conectado.';

            return response()->json(['message' => $message], 422);
        }

        $businessName = $svc->resolveBusinessName((int) $venta->empresa_id, $sucursalId, $technicalConfig, $publicConfig);

        [$body, $ticketUrl] = VentaTicketWhatsAppMessage::build($venta, $businessName, $venta->cliente);

        try {
            if ($ticketUrl) {
                $svc->sendTicketMessage($technicalConfig, $telefono, $body, $ticketUrl);
            } else {
                $svc->sendTextMessage($technicalConfig, $telefono, $body);
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Link client to sale if not already linked
        if ($cliente && !$venta->cliente_id) {
            $venta->update(['cliente_id' => $cliente->id]);
        }

        return response()->json([
            'message'    => 'Ticket enviado por WhatsApp correctamente.',
            'cliente_id' => $venta->cliente_id,
        ]);
    }

    public function imprimirTermico(Request $request, Venta $venta)
    {
        $config = $request->validate([
            'tipo_impresora' => ['nullable', 'string'],
            'ancho_papel' => ['nullable', 'string'],
            'mostrar_logo' => ['nullable', 'boolean'],
            'copias' => ['nullable', 'integer', 'min:1'],
            'datos' => ['nullable', 'string', 'max:2000000'], // ticket ya armado por el frontend
        ]);

        $configuracion = $this->getConfiguracion();
        $venta->load(['user', 'cliente', 'items.producto', 'pagos']);

        try {
            if (! empty($config['datos'])) {
                \App\Support\ConectorImpresora::enviar($configuracion['impresion'] ?? [], $config['datos']);
            } else {
                // Apps instaladas de versiones anteriores: no mandan el ticket armado.
                $this->imprimirTicketTermico($venta, $configuracion, $config);
            }
            return response()->json(['message' => 'Ticket impreso correctamente']);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al imprimir: ' . $e->getMessage()], 500);
        }
    }

    private function getConfiguracion(): array
    {
        $ctrl = new ConfiguracionController();
        return $ctrl->mergedConfig();
    }

    private function imprimirTicketTermico(Venta $venta, array $configuracion, array $requestConfig): void
    {
        $impresion = $configuracion['impresion'] ?? [];
        $ticket = $configuracion['ticket'] ?? [];

        $connector = \App\Support\ConectorImpresora::abrir($impresion);
        $printer = new \Mike42\Escpos\Printer($connector);

        // Caracteres por renglón, no milímetros.
        $ancho = (int) ($requestConfig['ancho_papel'] ?? $impresion['ancho_papel'] ?? 80) <= 58 ? 32 : 48;

        // Encabezado
        $printer->setJustification(\Mike42\Escpos\Printer::JUSTIFY_CENTER);
        if ($ticket['mostrar_datos_negocio'] ?? true) {
            $empresa = $configuracion['empresa'] ?? [];
            $nombreComercial = !empty($configuracion['nombre_comercial'])
                ? $configuracion['nombre_comercial']
                : ($empresa['nombre'] ?? 'Mi Empresa');
            $printer->text($nombreComercial . "\n");
            if (!empty($empresa['rfc'])) $printer->text("RFC: {$empresa['rfc']}\n");
            if (!empty($empresa['direccion'])) $printer->text($empresa['direccion'] . "\n");
            if (!empty($empresa['telefono'])) $printer->text("Tel: {$empresa['telefono']}\n");
        }
        if (!empty($ticket['encabezado'])) $printer->text($ticket['encabezado'] . "\n");

        $printer->text(str_repeat('-', $ancho) . "\n");

        if ($venta->devolucion_de_id) {
            $printer->text("*** DEVOLUCION ***\nDe la venta: {$venta->devolucionDe?->folio}\n");
        }

        // Folio y fecha
        if ($ticket['mostrar_folio'] ?? true) {
            $printer->text("Folio: {$venta->folio}\n");
        }
        if ($ticket['mostrar_fecha'] ?? true) {
            $printer->text("Fecha: " . $venta->created_at->copy()->setTimezone(\App\Support\Fechas::tz())->format($venta->capturada_at ? 'd/m/Y' : 'd/m/Y H:i') . "\n");
        }
        if ($ticket['mostrar_cajero'] ?? true) {
            $printer->text("Cajero: " . ($venta->user->name ?? 'N/A') . "\n");
        }

        $printer->text(str_repeat('-', $ancho) . "\n");

        // Items
        foreach ($venta->items as $item) {
            $nombre = $item->nombre_producto;
            $cantidad = $item->cantidadTexto() . ($item->unidad ? '' : 'x');
            $precio = number_format($item->precio_unitario, 2);
            $subtotal = number_format($item->subtotal, 2);

            $printer->text("{$cantidad} {$nombre}\n");
            foreach ($item->contenidoKit() as $pieza) {
                $printer->text("  {$pieza}\n");
            }
            if ($ticket['mostrar_precio_unitario'] ?? true) {
                $printer->text("  Precio: $" . $precio . "\n");
            }
            if ($ticket['mostrar_subtotal_linea'] ?? true) {
                $printer->text("  Subtotal: $" . $subtotal . "\n");
            }
            if ($item->promocion && $item->descuento > 0) {
                $printer->text("  {$item->promocion}: -$" . number_format($item->descuento, 2) . "\n");
            }
        }

        $printer->text(str_repeat('-', $ancho) . "\n");

        // Totales
        if ($ticket['mostrar_subtotal'] ?? true) {
            $printer->text("Subtotal: $" . number_format($venta->total + $venta->descuento - $venta->impuesto, 2) . "\n");
        }
        if (($ticket['mostrar_descuento'] ?? true) && $venta->descuento > 0) {
            $printer->text("Descuento: $" . number_format($venta->descuento, 2) . "\n");
        }
        if (($ticket['mostrar_iva'] ?? true) && $venta->impuesto > 0) {
            $printer->text("IVA: $" . number_format($venta->impuesto, 2) . "\n");
        }
        $printer->text("TOTAL: $" . number_format($venta->total, 2) . "\n");

        // Pagos
        if ($ticket['mostrar_metodo_pago'] ?? true) {
            foreach ($venta->pagos as $pago) {
                $printer->text("Pago ({$pago->metodo}): $" . number_format($pago->monto, 2) . "\n");
                if (($ticket['mostrar_cambio'] ?? true) && $pago->cambio > 0) {
                    $printer->text("Cambio: $" . number_format($pago->cambio, 2) . "\n");
                }
            }
        }

        // Cliente
        if ($venta->cliente) {
            $printer->text("Cliente: {$venta->cliente->nombre}\n");
        }

        $printer->text(str_repeat('-', $ancho) . "\n");
        $printer->setJustification(\Mike42\Escpos\Printer::JUSTIFY_CENTER);
        $printer->text((array_key_exists('pie_ticket', $ticket) ? $ticket['pie_ticket'] : 'Gracias por su compra') . "\n");

        $printer->cut();
        $printer->close();
    }

    /** Suma (signo 1) o quita (-1) la venta de los totales del turno; la mixta, cada parte en su método. */
    /**
     * Lo que baja la deuda del cliente al cancelar una venta a crédito. Si ya la abonó, aunque sea en parte,
     * hay dinero que regresarle y eso lo hace la devolución. Los abonos suelen ser al cliente y no a una venta:
     * por eso también se compara con todo lo que debe.
     */
    private function deudaPorQuitar(Venta $venta, ?Cliente $cliente): float
    {
        $credito = round((float) $venta->pagos()->where('metodo', 'credito')->sum('monto'), 2);
        if ($credito <= 0 || ! $venta->cliente_id) {
            return 0;
        }
        abort_if($venta->abonos()->exists() || round((float) $cliente?->saldo_credito, 2) < $credito, 422,
            'El cliente ya abonó a esta venta. Usa "Devolver productos": quita lo que falta por pagar y te dice cuánto regresarle.');

        return $credito;
    }

    private function actualizarCaja(Caja $caja, Venta $venta, int $signo): void
    {
        $partes = $venta->tipo_pago === 'mixto'
            ? $venta->pagos()->get()->groupBy('metodo')->map(fn ($p) => (float) $p->sum('monto'))->all()
            : [$venta->tipo_pago => (float) $venta->total];

        foreach ($partes as $metodo => $monto) {
            $caja->increment("total_{$metodo}", $signo * $monto);
        }
        $caja->increment('total_ventas', $signo * (float) $venta->total);
        $caja->increment('num_transacciones', $signo);
    }

    /**
     * Pago mixto: efectivo + tarjeta que suman exactamente el total. El efectivo va primero
     * (los tickets ponen ahí el cambio). El crédito no entra: su deuda se maneja con abonos.
     */
    private function pagosMixtos(array $pagos, float $total): array
    {
        $pagos = collect($pagos)->filter(fn ($p) => (float) $p['monto'] > 0)->sortBy('metodo')->values();
        abort_if($pagos->pluck('metodo')->all() !== ['efectivo', 'tarjeta'], 422, 'El pago mixto necesita una parte en efectivo y otra con tarjeta.');
        abort_if(abs($pagos->sum('monto') - $total) >= 0.01, 422,
            'El efectivo y la tarjeta suman $' . number_format($pagos->sum('monto'), 2) . ' y la venta es de $' . number_format($total, 2) . '.');

        return $pagos->all();
    }
}
