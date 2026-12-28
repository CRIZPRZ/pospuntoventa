<?php

namespace App\Http\Controllers\Api;

use App\Events\VentaCompletada;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\PedidoPago;
use App\Models\Venta;
use App\Services\CajaDineroService;
use App\Services\PedidoEntregaService;
use App\Services\WhatsAppService;
use App\Support\Fechas;
use App\Traits\EnviaCorreosTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PedidoController extends Controller
{
    use EnviaCorreosTrait, ScopesBySucursal;

    public function index(Request $request)
    {
        $query = $this->applySucursalScope(
            Pedido::with(['cliente:id,nombre,email,telefono', 'vendedor:id,name', 'cotizacion:id,folio', 'venta:id,folio'])->withSum('pagos as pagado', 'monto')
        );

        // Por entregar, de hoy, de mañana o atrasados: primero lo que se entrega antes. Sin `vista` (apps
        // anteriores) o con `todos`, lo más reciente.
        $vista = $request->input('vista');
        if ($filtro = $this->vistas()[$vista] ?? null) {
            $filtro($query);
            $query->orderByRaw('fecha_entrega IS NULL')->orderBy('fecha_entrega')->orderBy('id');
        } else {
            $query->latest()->latest('id');
        }

        // La pantalla manda `search`; `q` se conserva por compatibilidad.
        if ($search = $request->input('search') ?: $request->input('q')) {
            $query->where(function ($q) use ($search) {
                $q->where('folio', 'like', "%{$search}%")
                    ->orWhere('nombre_cliente', 'like', "%{$search}%")
                    ->orWhere('telefono_cliente', 'like', "%{$search}%")
                    ->orWhereHas('cliente', fn ($c) => $c->where('nombre', 'like', "%{$search}%")->orWhere('telefono', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('fecha_inicio')) {
            $query->whereDate('fecha', '>=', $request->fecha_inicio);
        }

        if ($request->filled('fecha_fin')) {
            $query->whereDate('fecha', '<=', $request->fecha_fin);
        }

        $pagina = $query->paginate($request->integer('per_page', 20))->toArray();
        if ($vista) {
            $pagina['conteos'] = collect($this->vistas())->map(fn ($filtro) => $filtro($this->applySucursalScope(Pedido::query()))->count());
        }

        return response()->json($pagina);
    }

    /** @return array<string, \Closure> Filtros de la lista. Lo entregado y lo cancelado ya no está pendiente. */
    private function vistas(): array
    {
        $hoy     = Fechas::hoy();
        $manana  = date('Y-m-d', strtotime("{$hoy} +1 day"));
        $pasado  = date('Y-m-d', strtotime("{$hoy} +2 days"));
        $abierto = fn ($q) => $q->whereNotIn('status', ['entregado', 'cancelado']);

        return [
            'por_entregar' => $abierto,
            'hoy'          => fn ($q) => $abierto($q)->where('fecha_entrega', '>=', $hoy)->where('fecha_entrega', '<', $manana),
            'manana'       => fn ($q) => $abierto($q)->where('fecha_entrega', '>=', $manana)->where('fecha_entrega', '<', $pasado),
            'atrasados'    => fn ($q) => $abierto($q)->where('fecha_entrega', '<', $hoy),
        ];
    }

    public function show(Pedido $pedido)
    {
        return response()->json($this->conPagos($pedido));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'cliente_id'                => 'nullable|exists:clientes,id',
            'nombre_cliente'            => 'nullable|string|max:255',
            'email_cliente'             => 'nullable|email|max:255',
            'telefono_cliente'          => 'nullable|string|max:40',
            'vendedor_id'               => 'nullable|exists:users,id',
            'fecha'                     => 'required|date',
            'fecha_entrega'             => 'nullable|date',
            'status'                    => ['nullable', Rule::in(array_keys(Pedido::ESTADOS))],
            'descuento'                 => 'nullable|numeric|min:0|max:100',
            'impuesto_pct'              => 'nullable|numeric|min:0|max:100',
            'notas'                     => 'nullable|string',
            // Lo que deja a cuenta al hacer el pedido.
            'anticipo'                  => 'nullable|array',
            'anticipo.monto'            => 'required_with:anticipo|numeric|min:0.01',
            'anticipo.metodo_pago'      => 'required_with:anticipo|in:efectivo,tarjeta,transferencia',
            'anticipo.caja_id'          => 'nullable|integer',
            'items'                     => 'required|array|min:1',
            'items.*.producto_id'       => 'nullable|exists:productos,id',
            'items.*.descripcion'       => 'required|string|max:500',
            'items.*.cantidad'          => 'required|numeric|min:0.001',
            'items.*.precio_unitario'   => 'required|numeric|min:0',
            'items.*.descuento'         => 'nullable|numeric|min:0|max:100',
        ]);

        $venta = null;
        $pedido = DB::transaction(function () use ($data, $request, &$venta) {
            $entregado = ($data['status'] ?? null) === 'entregado';
            $pedido = Pedido::create([
                'cliente_id'     => $data['cliente_id'] ?? null,
                'nombre_cliente' => $data['nombre_cliente'] ?? null,
                'email_cliente'  => $data['email_cliente'] ?? null,
                'telefono_cliente' => $data['telefono_cliente'] ?? null,
                'vendedor_id'    => $data['vendedor_id'] ?? auth()->id(),
                'fecha'          => $data['fecha'],
                'fecha_entrega'  => $data['fecha_entrega'] ?? null,
                'status'         => $entregado ? 'pendiente' : ($data['status'] ?? 'pendiente'),
                'descuento'      => $data['descuento'] ?? 0,
                'impuesto_pct'   => $data['impuesto_pct'] ?? 0,
                'notas'          => $data['notas'] ?? null,
            ]);

            $this->createItems($pedido, $data['items']);
            $this->calcularTotales($pedido);
            if (! empty($data['anticipo'])) {
                $this->registrarPago($pedido, $data['anticipo'], $request);
            }
            if ($entregado) {
                $venta = $this->marcarEntregado($pedido, $request);
            }

            return $pedido;
        });
        $this->avisarVenta($venta);

        $email = $pedido->email_cliente ?? $pedido->cliente?->email ?? null;
        if ($this->notifAlCrear() && $email) {
            try {
                $pedido->loadMissing(['cliente', 'vendedor:id,name', 'items']);
                $html = $this->buildEmailWrapper(
                    $this->buildPedidoBodyHtml($pedido),
                    'Pedido'
                );
                $this->enviarConCC($email, 'Pedido ' . $pedido->folio, $html);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Auto-envío pedido falló: ' . $e->getMessage());
            }
        }

        return response()->json($this->conPagos($pedido), 201);
    }

    public function update(Request $request, Pedido $pedido)
    {
        if ($pedido->status === 'entregado') {
            return response()->json(['message' => 'No se puede editar un pedido ya entregado'], 422);
        }

        $data = $request->validate([
            'cliente_id'                => 'nullable|exists:clientes,id',
            'nombre_cliente'            => 'nullable|string|max:255',
            'email_cliente'             => 'nullable|email|max:255',
            'telefono_cliente'          => 'nullable|string|max:40',
            'vendedor_id'               => 'nullable|exists:users,id',
            'fecha'                     => 'nullable|date',
            'fecha_entrega'             => 'nullable|date',
            'status'                    => ['nullable', Rule::in(array_keys(Pedido::ESTADOS))],
            'descuento'                 => 'nullable|numeric|min:0|max:100',
            'impuesto_pct'              => 'nullable|numeric|min:0|max:100',
            'notas'                     => 'nullable|string',
            'items'                     => 'nullable|array|min:1',
            'items.*.producto_id'       => 'nullable|exists:productos,id',
            'items.*.descripcion'       => 'required_with:items|string|max:500',
            'items.*.cantidad'          => 'required_with:items|numeric|min:0.001',
            'items.*.precio_unitario'   => 'required_with:items|numeric|min:0',
            'items.*.descuento'         => 'nullable|numeric|min:0|max:100',
        ]);

        $venta = null;
        DB::transaction(function () use ($data, $pedido, $request, &$venta) {
            Pedido::whereKey($pedido->id)->lockForUpdate()->first();
            abort_if($pedido->refresh()->status === 'entregado', 422, 'No se puede editar un pedido ya entregado');
            $entregado = ($data['status'] ?? null) === 'entregado';
            $pedido->update(array_filter([
                'cliente_id'     => $data['cliente_id'] ?? $pedido->cliente_id,
                'nombre_cliente' => $data['nombre_cliente'] ?? $pedido->nombre_cliente,
                'email_cliente'  => $data['email_cliente'] ?? $pedido->email_cliente,
                'vendedor_id'    => $data['vendedor_id'] ?? $pedido->vendedor_id,
                'fecha'          => $data['fecha'] ?? $pedido->fecha,
                'fecha_entrega'  => array_key_exists('fecha_entrega', $data) ? $data['fecha_entrega'] : $pedido->fecha_entrega,
                'status'         => $entregado ? $pedido->status : ($data['status'] ?? $pedido->status),
                'descuento'      => $data['descuento'] ?? $pedido->descuento,
                'impuesto_pct'   => $data['impuesto_pct'] ?? $pedido->impuesto_pct,
                'notas'          => array_key_exists('notas', $data) ? $data['notas'] : $pedido->notas,
            ], fn ($v) => $v !== null) + (array_key_exists('telefono_cliente', $data) ? ['telefono_cliente' => $data['telefono_cliente']] : []));

            if (!empty($data['items'])) {
                $pedido->items()->delete();
                $this->createItems($pedido, $data['items']);
                $this->calcularTotales($pedido->unsetRelation('items'));
                $pagado = $pedido->montoPagado();
                abort_if($pagado > (float) $pedido->total, 422, 'El cliente ya pagó $' . number_format($pagado, 2) . ' y el pedido quedaría en $' . number_format((float) $pedido->total, 2) . '. Devuélvele primero la diferencia.');
            }
            if ($entregado) {
                $venta = $this->marcarEntregado($pedido, $request);
            }
        });
        $this->avisarVenta($venta);

        return response()->json($this->conPagos($pedido));
    }

    public function cambiarStatus(Request $request, Pedido $pedido)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Pedido::ESTADOS))],
        ]);

        $venta = DB::transaction(function () use ($data, $pedido, $request) {
            $pedido = Pedido::whereKey($pedido->id)->lockForUpdate()->firstOrFail();
            if ($data['status'] === $pedido->status) {
                return null;
            }
            abort_if($pedido->venta_id !== null, 422, "Este pedido ya es la venta {$pedido->venta?->folio}. Para deshacerlo cancela esa venta: el pedido vuelve a Listo.");
            if ($data['status'] === 'entregado') {
                return $this->marcarEntregado($pedido, $request);
            }
            $pedido->update(['status' => $data['status']]);

            return null;
        });
        $this->avisarVenta($venta);

        return response()->json([
            'message' => 'Estado actualizado',
            'status'  => $data['status'],
        ]);
    }

    /** Cobra lo que falte (`pago`) y entrega el pedido: queda registrado como venta de hoy. */
    public function entregar(Request $request, Pedido $pedido)
    {
        $data = $request->validate([
            'pago'             => ['nullable', 'array'],
            'pago.monto'       => ['required_with:pago', 'numeric', 'min:0.01'],
            'pago.metodo_pago' => ['required_with:pago', 'in:efectivo,tarjeta,transferencia'],
            'pago.caja_id'     => ['nullable', 'integer'],
            // Ya se cobró en el Punto de Venta: registrarla otra vez la contaría doble.
            'sin_venta'        => ['nullable', 'boolean'],
        ]);

        $venta = DB::transaction(function () use ($data, $pedido, $request) {
            $pedido = Pedido::whereKey($pedido->id)->lockForUpdate()->firstOrFail();
            if (! empty($data['sin_venta'])) {
                abort_if($pedido->status === 'entregado', 422, 'Este pedido ya está entregado.');
                abort_if($pedido->montoPagado() > 0, 422, 'El cliente dejó dinero en este pedido: entrégalo con su venta.');
                $pedido->update(['status' => 'entregado']);

                return null;
            }
            if (! empty($data['pago'])) {
                $this->registrarPago($pedido, $data['pago'], $request);
            }

            return app(PedidoEntregaService::class)->entregar($pedido, $request->user());
        });
        $this->avisarVenta($venta);

        return response()->json($this->conPagos($pedido->refresh()));
    }

    /**
     * "Entregado" elegido como estado. Las apps anteriores a los anticipos lo usan sin registrar cobro y pueden haberlo
     * cobrado en el POS: si no hay dinero en el pedido solo cambia el estado.
     */
    private function marcarEntregado(Pedido $pedido, Request $request): ?Venta
    {
        if ($pedido->montoPagado() > 0) {
            return app(PedidoEntregaService::class)->entregar($pedido, $request->user());
        }
        $pedido->update(['status' => 'entregado']);

        return null;
    }

    /** Después de la transacción: manda las existencias a Mercado Libre. */
    private function avisarVenta(?Venta $venta): void
    {
        if ($venta) {
            VentaCompletada::dispatch($venta->load('items'));
        }
    }

    /** Cajas abiertas para elegir a cuál entra (o de cuál sale) el efectivo. */
    public function cajas(Request $request)
    {
        return response()->json(['data' => app(CajaDineroService::class)->opciones($request->user(), $this->sucursalId())]);
    }

    /** Anticipo o pago de lo que resta. Con `devolver` se le regresa dinero al cliente. */
    public function pagar(Request $request, Pedido $pedido)
    {
        $data = $request->validate([
            'monto'       => ['required', 'numeric', 'min:0.01'],
            'metodo_pago' => ['required', 'in:efectivo,tarjeta,transferencia'],
            'caja_id'     => ['nullable', 'integer'],
            'devolver'    => ['nullable', 'boolean'],
        ]);

        DB::transaction(fn () => $this->registrarPago($pedido, $data, $request));

        return response()->json($this->conPagos($pedido), 201);
    }

    /** Llamar en una transacción. */
    private function registrarPago(Pedido $pedido, array $datos, Request $request): void
    {
        // Bloqueado: dos cobros a la vez no pasan del total ni devuelven dos veces lo mismo.
        $pedido = Pedido::whereKey($pedido->id)->lockForUpdate()->firstOrFail();
        $monto  = round((float) $datos['monto'], 2);
        $pagado = $pedido->montoPagado();
        $resta  = round((float) $pedido->total - $pagado, 2);
        $pesos  = fn (float $n) => '$' . number_format($n, 2);
        $devolver = (bool) ($datos['devolver'] ?? false);
        abort_if($pedido->venta_id !== null, 422, "Este pedido ya es la venta {$pedido->venta?->folio}. Para regresarle dinero usa “Devolver productos” en Ventas.");

        if ($devolver) {
            abort_if($monto > $pagado, 422, "No se puede devolver más de lo que ha pagado: {$pesos($pagado)}.");
        } else {
            abort_if($pedido->status === 'cancelado', 422, 'El pedido está cancelado: no se le pueden registrar pagos.');
            abort_if($monto > $resta, 422, $resta > 0 ? "Solo faltan {$pesos($resta)} por pagar." : 'Este pedido ya está pagado.');
        }

        $dinero = app(CajaDineroService::class);
        $caja   = $dinero->cajaDeEfectivo($datos, $request->user(), $this->sucursalId());
        if ($devolver && $caja) {
            $hay = $dinero->resumenCaja($caja)['efectivo_esperado'];
            abort_if($monto > $hay, 422, "No alcanza: en la caja hay {$pesos($hay)}.");
        }

        PedidoPago::create([
            'empresa_id'    => $pedido->empresa_id,
            'sucursal_id'   => $caja?->sucursal_id ?? $this->sucursalId() ?? $pedido->sucursal_id,
            'pedido_id'     => $pedido->id,
            'monto'         => $devolver ? -$monto : $monto,
            'metodo_pago'   => $datos['metodo_pago'],
            'caja_id'       => $caja?->id,
            'fuera_de_caja' => $datos['metodo_pago'] === 'efectivo' && array_key_exists('caja_id', $datos) && ! $caja,
            'user_id'       => $request->user()->id,
        ]);
    }

    /** El pedido como lo pinta la pantalla: con sus pagos y `pagado`, la suma. */
    private function conPagos(Pedido $pedido): Pedido
    {
        return $pedido->load(['cliente', 'vendedor:id,name', 'items.producto', 'cotizacion:id,folio', 'venta:id,folio', 'pagos.user:id,name', 'pagos.caja:id,user_id', 'pagos.caja.user:id,name'])
            ->loadSum('pagos as pagado', 'monto');
    }

    public function enviar(Pedido $pedido)
    {
        $pedido->load(['cliente', 'vendedor:id,name', 'items.producto']);
        $email = $pedido->email_cliente ?? $pedido->cliente?->email ?? null;

        if (!$email) {
            return response()->json(['message' => 'No hay email configurado para este pedido'], 422);
        }

        try {
            $html = $this->buildEmailWrapper($this->buildPedidoBodyHtml($pedido), 'Pedido');
            $this->enviarConCC($email, 'Pedido ' . $pedido->folio, $html);
            return response()->json(['message' => 'Correo enviado a ' . $email]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Error enviando pedido: ' . $e->getMessage());
            return response()->json(['message' => 'Error al enviar: ' . $e->getMessage()], 500);
        }
    }

    public function recordar(Pedido $pedido)
    {
        $pedido->load(['cliente', 'vendedor:id,name', 'items.producto']);
        $email = $pedido->email_cliente ?? $pedido->cliente?->email ?? null;

        if (!$email) {
            return response()->json(['message' => 'No hay email configurado para este pedido'], 422);
        }

        try {
            $config  = $this->getConfig();
            $empresa = $config['empresa'] ?? [];
            $tel     = $empresa['telefono'] ?? '';
            $dir     = $empresa['direccion'] ?? '';

            $recordatorioHtml = '<div style="padding:16px;background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;margin-bottom:20px">
                <p style="margin:0 0 4px;font-weight:700;color:#d97706">🔔 Tu pedido está listo para recolección</p>
                <p style="margin:0;color:#92400e;font-size:13px">Puedes pasar a recogerlo en cualquier momento.</p>'
                . ($dir ? '<p style="margin:8px 0 0;color:#92400e;font-size:13px">📍 ' . htmlspecialchars($dir) . '</p>' : '')
                . ($tel ? '<p style="margin:4px 0 0;color:#92400e;font-size:13px">📞 ' . htmlspecialchars($tel) . '</p>' : '')
                . '</div>';

            $html = $this->buildEmailWrapper(
                $recordatorioHtml . $this->buildPedidoBodyHtml($pedido),
                'Recordatorio de recolección'
            );
            $this->enviarConCC($email, 'Recordatorio: Pedido ' . $pedido->folio . ' listo para recolección', $html);
            return response()->json(['message' => 'Recordatorio enviado a ' . $email]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Error enviando recordatorio: ' . $e->getMessage());
            return response()->json(['message' => 'Error al enviar: ' . $e->getMessage()], 500);
        }
    }

    public function enviarWhatsApp(Request $request, Pedido $pedido)
    {
        $data = $request->validate([
            'cliente_id' => ['nullable', 'integer'],
            'telefono'   => ['nullable', 'string', 'max:30'],
        ]);

        $pedido->load(['items']);

        $telefono = null;
        if (!empty($data['cliente_id'])) {
            $cliente = Cliente::query()->find($data['cliente_id']);
            if (!$cliente) {
                return response()->json(['message' => 'El cliente no pertenece a tu empresa.'], 422);
            }
            // Use explicitly provided phone; fallback to stored client phone
            $telefono = !empty($data['telefono']) ? $data['telefono'] : $cliente?->telefono;
            if (!$pedido->cliente_id) {
                $pedido->update(['cliente_id' => $cliente->id]);
            }
            // Always persist the corrected phone on the client
            if (!empty($data['telefono']) && $cliente) {
                $cliente->update(['telefono' => $data['telefono']]);
            }
        } elseif (!empty($data['telefono'])) {
            $telefono = $data['telefono'];
            if ($pedido->cliente_id) {
                Cliente::query()
                    ->where('id', $pedido->cliente_id)
                    ->update(['telefono' => $telefono]);
            }
        }
        if (!empty($data['telefono'])) {
            $pedido->update(['telefono_cliente' => $data['telefono']]);
        }
        $telefono = $telefono ?: $pedido->telefono_cliente;

        if (!$telefono) {
            return response()->json(['message' => 'No se encontró número de teléfono.'], 422);
        }

        $svc = app(WhatsAppService::class);
        $sucursalId = $pedido->sucursal_id ? (int) $pedido->sucursal_id : null;

        if (!$svc->isFeatureEnabled((int) $pedido->empresa_id, $sucursalId, 'auto_send_order_ready')) {
            return response()->json(['message' => 'El envío de pedidos por WhatsApp está desactivado en Configuración.'], 422);
        }

        $publicConfig = $svc->resolvePublicConfig((int) $pedido->empresa_id, $sucursalId);
        $technicalConfig = $svc->resolveTechnicalConfig((int) $pedido->empresa_id, $sucursalId);

        if (!$svc->isConnected($technicalConfig)) {
            return response()->json(['message' => 'WhatsApp no está conectado.'], 422);
        }

        $businessName = $svc->resolveBusinessName((int) $pedido->empresa_id, $sucursalId, $technicalConfig, $publicConfig);

        $itemLines = $pedido->items->take(5)->map(function ($item) {
            return '▸ ' . ($item->descripcion ?? $item->nombre_producto ?? '—') . ' × ' . $item->cantidad
                . ' — $' . number_format((float) ($item->precio_unitario * $item->cantidad), 2);
        })->implode("\n");

        if ($pedido->items->count() > 5) {
            $itemLines .= "\n▸ _y " . ($pedido->items->count() - 5) . ' producto(s) más_';
        }

        $entrega = $pedido->fecha_entrega
            ? '📅 *Entrega:* ' . (is_string($pedido->fecha_entrega) ? $pedido->fecha_entrega : $pedido->fecha_entrega->format('d/m/Y'))
            : null;

        $body = implode("\n", array_filter([
            "🛒 *{$this->tituloWhatsApp($pedido)} — {$businessName}*",
            '',
            "🔖 *Folio:* {$pedido->folio}",
            '💰 *Total:* $' . number_format((float) $pedido->total, 2),
            ...$this->lineasPago($pedido),
            $entrega,
            '',
            '*Productos:*',
            $itemLines,
        ]));

        $ticketUrl = $pedido->ticket_token
            ? WhatsAppService::publicUrl('/t/pedido/' . $pedido->ticket_token)
            : null;

        try {
            if ($ticketUrl) {
                $svc->sendTicketMessage($technicalConfig, $telefono, $body, $ticketUrl, 'Ver pedido completo');
            } else {
                $svc->sendTextMessage($technicalConfig, $telefono, $body);
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Pedido enviado por WhatsApp.']);
    }

    public function recordarWhatsApp(Request $request, Pedido $pedido)
    {
        $data = $request->validate([
            'cliente_id' => ['nullable', 'integer'],
            'telefono'   => ['nullable', 'string', 'max:30'],
        ]);

        $telefono = null;
        if (!empty($data['cliente_id'])) {
            $cliente = Cliente::query()->find($data['cliente_id']);
            if (!$cliente) {
                return response()->json(['message' => 'El cliente no pertenece a tu empresa.'], 422);
            }
            $telefono = !empty($data['telefono']) ? $data['telefono'] : $cliente?->telefono;
            if (!empty($data['telefono']) && $cliente) {
                $cliente->update(['telefono' => $data['telefono']]);
            }
        } elseif (!empty($data['telefono'])) {
            $telefono = $data['telefono'];
        }
        $telefono = $telefono ?: $pedido->telefono_cliente;

        if (!$telefono) {
            return response()->json(['message' => 'No se encontró número de teléfono.'], 422);
        }

        $svc = app(WhatsAppService::class);
        $sucursalId = $pedido->sucursal_id ? (int) $pedido->sucursal_id : null;

        if (!$svc->isFeatureEnabled((int) $pedido->empresa_id, $sucursalId, 'auto_send_order_ready')) {
            return response()->json(['message' => 'Los avisos de pedidos por WhatsApp están desactivados en Configuración.'], 422);
        }

        $publicConfig = $svc->resolvePublicConfig((int) $pedido->empresa_id, $sucursalId);
        $technicalConfig = $svc->resolveTechnicalConfig((int) $pedido->empresa_id, $sucursalId);

        if (!$svc->isConnected($technicalConfig)) {
            return response()->json(['message' => 'WhatsApp no está conectado.'], 422);
        }

        $businessName = $svc->resolveBusinessName((int) $pedido->empresa_id, $sucursalId, $technicalConfig, $publicConfig);

        $config  = $this->getConfig();
        $empresa = $config['empresa'] ?? [];

        $body = implode("\n", array_filter([
            "🔔 *¡Tu pedido está listo para recoger!*",
            '',
            "🏪 *{$businessName}*",
            "🔖 *Pedido:* {$pedido->folio}",
            '💰 *Total:* $' . number_format((float) $pedido->total, 2),
            ...($this->lineasPago($pedido) ?: ['💵 *Por pagar:* $' . number_format((float) $pedido->total, 2)]),
            !empty($empresa['direccion']) ? '📍 ' . $empresa['direccion'] : null,
            !empty($empresa['telefono'])  ? '📞 ' . $empresa['telefono']  : null,
        ]));

        $ticketUrl = $pedido->ticket_token
            ? WhatsAppService::publicUrl('/t/pedido/' . $pedido->ticket_token)
            : null;

        try {
            if ($ticketUrl) {
                $svc->sendTicketMessage($technicalConfig, $telefono, $body, $ticketUrl, 'Ver pedido completo');
            } else {
                $svc->sendTextMessage($technicalConfig, $telefono, $body);
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Recordatorio enviado por WhatsApp.']);
    }

    public function destroy(Pedido $pedido)
    {
        if (in_array($pedido->status, ['enviado', 'entregado'])) {
            return response()->json(['message' => "No se puede eliminar un pedido en estado '{$pedido->status}'"], 422);
        }

        $pagado = $pedido->montoPagado();
        if ($pagado > 0) {
            return response()->json(['message' => 'El cliente dejó $' . number_format($pagado, 2) . ' en este pedido. Devuélvelos antes de eliminarlo.'], 422);
        }

        $pedido->delete();

        return response()->json(['message' => 'Pedido eliminado']);
    }

    private function tituloWhatsApp(Pedido $pedido): string
    {
        return match ($pedido->status) {
            'listo'     => 'Tu pedido está listo',
            'enviado'   => 'Tu pedido va en camino',
            'entregado' => 'Pedido entregado',
            'cancelado' => 'Pedido cancelado',
            default     => 'Pedido confirmado',
        };
    }

    /** @return string[] Anticipo y lo que resta, para WhatsApp. */
    private function lineasPago(Pedido $pedido): array
    {
        return collect($pedido->renglonesPago())
            ->map(fn ($monto, $etiqueta) => "💵 *{$etiqueta}:* $" . number_format($monto, 2))->values()->all();
    }

    private function buildPedidoBodyHtml(Pedido $pedido): string
    {
        $color         = $this->getNotifConfig()['color_primario'] ?? '#7c3aed';
        $nombreCliente = htmlspecialchars($pedido->cliente?->nombre ?? $pedido->nombre_cliente ?? 'Cliente general');
        $fecha         = $pedido->fecha instanceof \Carbon\Carbon
            ? $pedido->fecha->format('d/m/Y')
            : (is_string($pedido->fecha) ? substr($pedido->fecha, 0, 10) : '—');
        $entrega = $pedido->fecha_entrega
            ? (is_string($pedido->fecha_entrega) ? substr($pedido->fecha_entrega, 0, 10) : $pedido->fecha_entrega->format('d/m/Y'))
            : 'Sin fecha de entrega';

        $itemsHtml = '';
        foreach ($pedido->items as $item) {
            $itemsHtml .= sprintf(
                '<tr><td style="padding:8px;border-bottom:1px solid #f3f4f6">%s</td>
                 <td style="padding:8px;border-bottom:1px solid #f3f4f6;text-align:center">%s</td>
                 <td style="padding:8px;border-bottom:1px solid #f3f4f6;text-align:right">$%s</td>
                 <td style="padding:8px;border-bottom:1px solid #f3f4f6;text-align:right;font-weight:600">$%s</td></tr>',
                htmlspecialchars($item->descripcion),
                (string) $item->cantidad,
                number_format($item->precio_unitario, 2),
                number_format($item->subtotal, 2)
            );
        }

        $totalesHtml = '';
        if ($pedido->descuento > 0) {
            $totalesHtml .= '<tr><td style="text-align:right;padding:4px 8px;color:#6b7280">Descuento (' . $pedido->descuento . '%):</td>
                <td style="text-align:right;padding:4px 8px;color:#d97706">-$' . number_format($pedido->desglose()['descuento'], 2) . '</td></tr>';
        }
        if ($pedido->impuesto_pct > 0) {
            $totalesHtml .= '<tr><td style="text-align:right;padding:4px 8px;color:#6b7280">IVA (' . $pedido->impuesto_pct . '%):</td>
                <td style="text-align:right;padding:4px 8px">$' . number_format($pedido->desglose()['impuesto'], 2) . '</td></tr>';
        }

        $pagosHtml = '';
        foreach ($pedido->renglonesPago() as $etiqueta => $monto) {
            $pagosHtml .= '<tr><td style="text-align:right;padding:4px 8px;color:#6b7280">' . $etiqueta . ':</td>
                <td style="text-align:right;padding:4px 8px;font-weight:600">$' . number_format($monto, 2) . '</td></tr>';
        }

        $notasHtml = $pedido->notas
            ? '<div style="margin-top:20px;padding:12px;background:#f9fafb;border-radius:8px;border:1px solid #e5e7eb">
                <p style="margin:0 0 4px;font-size:11px;color:#9ca3af;text-transform:uppercase;letter-spacing:.05em">Notas</p>
                <p style="margin:0;font-size:13px;color:#374151">' . htmlspecialchars($pedido->notas) . '</p></div>'
            : '';

        return '<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:20px">
  <div style="padding:12px;background:#f9fafb;border-radius:8px;border:1px solid #e5e7eb">
    <p style="margin:0 0 2px;font-size:11px;color:#9ca3af;text-transform:uppercase">Cliente</p>
    <p style="margin:0;font-weight:600;color:#111827">' . $nombreCliente . '</p>
  </div>
  <div style="padding:12px;background:#f9fafb;border-radius:8px;border:1px solid #e5e7eb">
    <p style="margin:0 0 2px;font-size:11px;color:#9ca3af;text-transform:uppercase">Folio / Estado</p>
    <p style="margin:0;font-weight:600;color:' . $color . '">' . $pedido->folio . '</p>
    <p style="margin:2px 0 0;font-size:11px;color:#6b7280">' . (Pedido::ESTADOS[$pedido->status] ?? $pedido->status) . '</p>
  </div>
  <div style="padding:12px;background:#f9fafb;border-radius:8px;border:1px solid #e5e7eb">
    <p style="margin:0 0 2px;font-size:11px;color:#9ca3af;text-transform:uppercase">Fecha</p>
    <p style="margin:0;font-weight:600;color:#111827">' . $fecha . '</p>
  </div>
  <div style="padding:12px;background:#f9fafb;border-radius:8px;border:1px solid #e5e7eb">
    <p style="margin:0 0 2px;font-size:11px;color:#9ca3af;text-transform:uppercase">Entrega estimada</p>
    <p style="margin:0;font-weight:600;color:#111827">' . $entrega . '</p>
  </div>
</div>

<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;margin-bottom:12px">
  <thead>
    <tr style="background:#f3f4f6">
      <th style="padding:10px 8px;text-align:left;font-size:11px;color:#6b7280;text-transform:uppercase">Descripción</th>
      <th style="padding:10px 8px;text-align:center;font-size:11px;color:#6b7280;text-transform:uppercase">Cant.</th>
      <th style="padding:10px 8px;text-align:right;font-size:11px;color:#6b7280;text-transform:uppercase">P.U.</th>
      <th style="padding:10px 8px;text-align:right;font-size:11px;color:#6b7280;text-transform:uppercase">Subtotal</th>
    </tr>
  </thead>
  <tbody>' . $itemsHtml . '</tbody>
</table>

<table width="300" cellpadding="0" cellspacing="0" style="margin-left:auto">
  ' . $totalesHtml . '
  <tr>
    <td style="text-align:right;padding:8px;font-size:16px;font-weight:700;color:' . $color . ';border-top:2px solid #e5e7eb">TOTAL:</td>
    <td style="text-align:right;padding:8px;font-size:16px;font-weight:700;color:' . $color . ';border-top:2px solid #e5e7eb">$' . number_format($pedido->total, 2) . '</td>
  </tr>
  ' . $pagosHtml . '
</table>' . $notasHtml;
    }

    private function createItems(Pedido $pedido, array $items): void
    {
        ksort($items); // validate() pone primero los renglones con producto
        foreach ($items as $itemData) {
            $desc = $itemData['descuento'] ?? 0;
            PedidoItem::create([
                'pedido_id'       => $pedido->id,
                'producto_id'     => $itemData['producto_id'] ?? null,
                'descripcion'     => $itemData['descripcion'],
                'cantidad'        => $itemData['cantidad'],
                'precio_unitario' => $itemData['precio_unitario'],
                'descuento'       => $desc,
                'subtotal'        => PedidoItem::calcularSubtotal($itemData['cantidad'], $itemData['precio_unitario'], $desc),
            ]);
        }
    }

    private function calcularTotales(Pedido $pedido): void
    {
        $pedido->loadMissing('items');
        $subtotalBruto  = $pedido->items->sum('subtotal');
        $descuentoMonto = $subtotalBruto * ($pedido->descuento / 100);
        $base           = $subtotalBruto - $descuentoMonto;
        $impuestoMonto  = $base * ($pedido->impuesto_pct / 100);
        $pedido->subtotal = round($base, 2);
        $pedido->total    = round($base + $impuestoMonto, 2);
        $pedido->save();
    }
}
