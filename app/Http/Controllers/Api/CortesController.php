<?php

namespace App\Http\Controllers\Api;

use App\Support\Fechas;
use App\Http\Controllers\Controller;
use App\Models\CorteCompartido;
use App\Models\Empresa;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\WhatsAppService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CortesController extends Controller
{
    public function hoy(Request $request)
    {
        $fecha      = $request->get('fecha') ?: Fechas::hoy();
        $rango      = Fechas::rangoDia($fecha);
        $cajeroId   = $request->get('cajero_id', $request->get('cajero'));
        $empresaId  = app()->bound('tenant_id')  ? (int) app('tenant_id')  : null;
        $sucursalId = app()->bound('sucursal_id') ? (int) app('sucursal_id') : null;

        $query = DB::table('ventas')
            ->join('users', 'ventas.user_id', '=', 'users.id')
            ->whereBetween('ventas.created_at', $rango)
            ->where('ventas.estado', '!=', 'cancelada');

        if ($empresaId) {
            $query->where('ventas.empresa_id', $empresaId);
        }
        if ($sucursalId) {
            $query->where('ventas.sucursal_id', $sucursalId);
        }
        if ($cajeroId) {
            $query->where('ventas.user_id', $cajeroId);
        }

        $ventas = $query->select('ventas.*', 'users.name as cajero_nombre')->get();

        $pagosQuery = DB::table('pagos')
            ->join('ventas as vp', 'vp.id', '=', 'pagos.venta_id')
            ->whereBetween('vp.created_at', $rango)
            ->where('vp.estado', '!=', 'cancelada');

        if ($empresaId) {
            $pagosQuery->where('vp.empresa_id', $empresaId);
        }
        if ($sucursalId) {
            $pagosQuery->where('vp.sucursal_id', $sucursalId);
        }
        if ($cajeroId) {
            $pagosQuery->where('vp.user_id', $cajeroId);
        }

        $pagosPorMetodo = $pagosQuery
            ->select('pagos.metodo', DB::raw('SUM(pagos.monto) as total'))
            ->groupBy('pagos.metodo')
            ->pluck('total', 'metodo');

        $totalEfectivo = (float) ($pagosPorMetodo['efectivo'] ?? 0);
        $totalTarjeta  = (float) ($pagosPorMetodo['tarjeta'] ?? 0);
        $totalCredito  = (float) ($pagosPorMetodo['credito'] ?? 0);
        // Pedidos entregados: su dinero entró a la caja cuando el cliente lo dejó.
        $totalPedidos  = (float) ($pagosPorMetodo['anticipo'] ?? 0);

        $cajaQuery = DB::table('cajas')->whereBetween('abierta_at', $rango);
        if ($empresaId) {
            $cajaQuery->where('empresa_id', $empresaId);
        }
        if ($sucursalId) {
            $cajaQuery->where('sucursal_id', $sucursalId);
        }
        if ($cajeroId) {
            $cajaQuery->where('user_id', $cajeroId);
        }
        $cajas = $cajaQuery->latest('abierta_at')->get()->keyBy('id');
        $caja  = $cajas->first();

        // Entrega de turno: el fondo de quien recibe ya trae las ventas del turno anterior, que abajo se
        // suman completas. Se regresa hasta el primer turno de la cadena que entra en este corte.
        $primera = $caja;
        while ($primera?->recibida_de_caja_id && $cajas->has($primera->recibida_de_caja_id)) {
            $primera = $cajas[$primera->recibida_de_caja_id];
        }
        $fondoInicial = $primera ? (float) $primera->fondo_inicial : 0;

        // Caja chica/grande: lo que entró y salió de la caja de ventas ese día.
        $movCaja = fn (string $columna) => (float) DB::table('movimientos_caja')
            ->join('cajas as cm', 'cm.id', '=', "movimientos_caja.$columna")
            ->whereNull('movimientos_caja.cancelado_at')
            ->whereBetween('movimientos_caja.created_at', $rango)
            ->when($empresaId, fn ($q) => $q->where('movimientos_caja.empresa_id', $empresaId))
            ->when($sucursalId, fn ($q) => $q->where('movimientos_caja.sucursal_id', $sucursalId))
            ->when($cajeroId, fn ($q) => $q->where('cm.user_id', $cajeroId))
            ->sum('movimientos_caja.monto');
        $entradaCambio = $movCaja('destino_caja_id');
        $salidasCaja   = $movCaja('origen_caja_id');

        // Pagos de clientes = abonos a su deuda + anticipos de pedidos.
        $pagosClientes = 0.0;
        $clientesCaja  = 0.0;
        foreach (['abonos', 'pedido_pagos'] as $tabla) {
            $recibido = DB::table($tabla)->whereBetween('created_at', $rango)
                ->when($empresaId, fn ($q) => $q->where('empresa_id', $empresaId))
                ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId));
            $pagosClientes += (float) (clone $recibido)->sum('monto');
            // Al efectivo solo se suma lo que se recibió en efectivo y entró a la caja.
            $clientesCaja += (float) $recibido->where('metodo_pago', 'efectivo')->where('fuera_de_caja', false)->sum('monto');
        }

        // Del efectivo solo se resta lo que se pagó en efectivo y era de la caja.
        $pagosProveedores = 0;
        $proveedoresCaja  = 0;
        if (DB::getSchemaBuilder()->hasTable('pagos_proveedores')) {
            $ppQuery = DB::table('pagos_proveedores')->whereBetween('created_at', $rango);
            if ($empresaId) {
                $ppQuery->where('empresa_id', $empresaId);
            }
            if ($sucursalId) {
                $ppQuery->where('sucursal_id', $sucursalId);
            }
            $pagosProveedores = (clone $ppQuery)->sum('monto');
            $proveedoresCaja  = $ppQuery->where('metodo_pago', 'efectivo')->where('fuera_de_caja', false)->sum('monto');
        }

        $ventasPorProveedorQuery = DB::table('venta_items')
            ->join('ventas as v2', 'v2.id', '=', 'venta_items.venta_id')
            // leftJoin: los renglones de venta libre no tienen producto y caen en "SIN PROVEEDOR".
            ->leftJoin('productos', 'productos.id', '=', 'venta_items.producto_id')
            ->leftJoin('proveedores', 'proveedores.id', '=', 'productos.proveedor_id')
            ->whereBetween('v2.created_at', $rango)
            ->where('v2.estado', '!=', 'cancelada');

        if ($empresaId) {
            $ventasPorProveedorQuery->where('v2.empresa_id', $empresaId);
        }
        if ($sucursalId) {
            $ventasPorProveedorQuery->where('v2.sucursal_id', $sucursalId);
        }
        if ($cajeroId) {
            $ventasPorProveedorQuery->where('v2.user_id', $cajeroId);
        }

        $ventasPorDepto = $ventasPorProveedorQuery
            ->select(
                DB::raw('COALESCE(proveedores.nombre, "SIN PROVEEDOR") as nombre'),
                DB::raw('SUM(venta_items.subtotal) as monto')
            )
            ->groupBy('proveedores.id', 'proveedores.nombre')
            ->get()
            ->map(fn($row) => ['nombre' => $row->nombre, 'monto' => $row->monto])
            ->values();

        $cajeroNombre    = $cajeroId ? ($ventas->first()->cajero_nombre ?? 'N/A') : 'TODOS';
        $totalDineroCaja = $fondoInicial + $entradaCambio + $totalEfectivo + $clientesCaja - $proveedoresCaja - $salidasCaja;

        return response()->json([
            'id'         => null,
            'fecha'      => $fecha,
            'hora'       => now()->format('h:i A'),
            'num_ventas' => $ventas->whereNull('devolucion_de_id')->count(),
            'cajero'     => $cajeroNombre,
            'caja'       => $caja->nombre ?? 'Caja Principal',
            'entradas_efectivo' => [
                'inicio_caja'    => $fondoInicial,
                'entrada_cambio' => $entradaCambio,
                'total'          => $fondoInicial + $entradaCambio,
            ],
            'dinero_caja' => [
                'pagos_efectivo'    => $totalEfectivo,
                'entradas_efectivo' => $fondoInicial + $entradaCambio,
                'pagos_clientes'    => $clientesCaja,
                'pago_proveedores'  => $proveedoresCaja,
                'salidas_caja'      => $salidasCaja,
                'total'             => $totalDineroCaja,
            ],
            'ventas_contado' => [
                'efectivo' => $totalEfectivo,
                'tarjeta'  => $totalTarjeta,
                'vales'    => 0.00,
                'credito'  => $totalCredito,
                'pedidos'  => $totalPedidos,
                'total'    => $totalEfectivo + $totalTarjeta,
            ],
            'ventas_credito' => [
                'total' => $totalCredito,
            ],
            'ventas_departamento' => $ventasPorDepto,
            'pagos_clientes'      => $pagosClientes,
            'pagos_proveedores'   => $pagosProveedores,
            'ventas_totales'      => $totalEfectivo + $totalTarjeta + $totalCredito + $totalPedidos,
        ]);
    }

    /**
     * Corte de varios días (semana o rango): totales del periodo y desglose por día.
     * Mismas fuentes que el corte del día (pagos por método, abonos, pagos a proveedores,
     * movimientos de caja chica/grande). El fondo inicial NO se suma: es el mismo efectivo
     * que pasa de un día a otro, sumarlo inflaría el periodo.
     */
    public function periodo(Request $request)
    {
        $data = $request->validate([
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin'    => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'cajero_id'    => ['nullable', 'integer'],
        ]);
        $desde = $data['fecha_inicio'];
        $hasta = $data['fecha_fin'];
        if (\Illuminate\Support\Carbon::parse($desde)->diffInDays(\Illuminate\Support\Carbon::parse($hasta)) > 92) {
            return response()->json(['message' => 'El periodo puede ser de máximo 3 meses.'], 422);
        }

        $rango      = [Fechas::inicioDia($desde), Fechas::finDia($hasta)];
        $cajeroId   = $data['cajero_id'] ?? null;
        $empresaId  = app()->bound('tenant_id')  ? (int) app('tenant_id')  : null;
        $sucursalId = app()->bound('sucursal_id') ? (int) app('sucursal_id') : null;

        $scope = function ($q, string $t, bool $porCajero = true) use ($empresaId, $sucursalId, $cajeroId) {
            return $q->when($empresaId, fn ($q) => $q->where("$t.empresa_id", $empresaId))
                ->when($sucursalId, fn ($q) => $q->where("$t.sucursal_id", $sucursalId))
                ->when($porCajero && $cajeroId, fn ($q) => $q->where("$t.user_id", $cajeroId));
        };

        $dia = fn (string $col) => Fechas::sqlDia($col);

        $ventas = $scope(DB::table('ventas'), 'ventas')
            ->whereBetween('ventas.created_at', $rango)->where('ventas.estado', '!=', 'cancelada')
            ->selectRaw($dia('ventas.created_at').' as fecha, COUNT(CASE WHEN devolucion_de_id IS NULL THEN 1 END) as n')
            ->groupBy('fecha')->pluck('n', 'fecha');

        $pagos = $scope(DB::table('pagos')->join('ventas', 'ventas.id', '=', 'pagos.venta_id'), 'ventas')
            ->whereBetween('ventas.created_at', $rango)->where('ventas.estado', '!=', 'cancelada')
            ->selectRaw($dia('ventas.created_at').' as fecha, pagos.metodo, SUM(pagos.monto) as total')
            ->groupBy('fecha', 'pagos.metodo')->get();

        $porDiaSimple = fn ($q, string $t) => $q->whereBetween("$t.created_at", $rango)
            ->selectRaw($dia("$t.created_at").' as fecha, SUM(monto) as total')
            ->groupBy('fecha')->pluck('total', 'fecha');

        // `pagos_clientes` y `pagos_proveedores` = efectivo de la caja (lo que cambia el neto); lo demás va aparte, solo informativo.
        $deCaja = fn (string $t, bool $si) => $porDiaSimple($scope(DB::table($t), $t, false)
            ->whereRaw(($si ? '' : 'NOT ') . "(metodo_pago = 'efectivo' AND fuera_de_caja = 0)"), $t);
        $abonos = $deCaja('abonos', true);
        $abonosOtros = $deCaja('abonos', false);
        $anticipos = $deCaja('pedido_pagos', true);
        $anticiposOtros = $deCaja('pedido_pagos', false);
        $proveedores = $deCaja('pagos_proveedores', true);
        $proveedoresOtros = $deCaja('pagos_proveedores', false);

        $movCaja = fn (string $columna) => DB::table('movimientos_caja')
            ->join('cajas as cm', 'cm.id', '=', "movimientos_caja.$columna")
            ->whereNull('movimientos_caja.cancelado_at')
            ->whereBetween('movimientos_caja.created_at', $rango)
            ->when($empresaId, fn ($q) => $q->where('movimientos_caja.empresa_id', $empresaId))
            ->when($sucursalId, fn ($q) => $q->where('movimientos_caja.sucursal_id', $sucursalId))
            ->when($cajeroId, fn ($q) => $q->where('cm.user_id', $cajeroId))
            ->selectRaw($dia('movimientos_caja.created_at').' as fecha, SUM(movimientos_caja.monto) as total')
            ->groupBy('fecha')->pluck('total', 'fecha');
        $entradas = $movCaja('destino_caja_id');
        $salidas  = $movCaja('origen_caja_id');

        $porDia = [];
        $totales = array_fill_keys(['num_ventas', 'efectivo', 'tarjeta', 'credito', 'pedidos', 'ventas_totales', 'pagos_clientes', 'pagos_proveedores', 'entradas_caja', 'salidas_caja', 'efectivo_neto'], 0.0);
        for ($d = \Illuminate\Support\Carbon::parse($desde); $d->toDateString() <= $hasta; $d->addDay()) {
            $f = $d->toDateString();
            $metodo = fn (string $m) => (float) ($pagos->first(fn ($p) => $p->fecha === $f && $p->metodo === $m)->total ?? 0);
            $fila = [
                'fecha'             => $f,
                'num_ventas'        => (int) ($ventas[$f] ?? 0),
                'efectivo'          => $metodo('efectivo'),
                'tarjeta'           => $metodo('tarjeta'),
                'credito'           => $metodo('credito'),
                'pedidos'           => $metodo('anticipo'),
                'pagos_clientes'    => (float) ($abonos[$f] ?? 0) + (float) ($anticipos[$f] ?? 0),
                'pagos_proveedores' => (float) ($proveedores[$f] ?? 0),
                'entradas_caja'     => (float) ($entradas[$f] ?? 0),
                'salidas_caja'      => (float) ($salidas[$f] ?? 0),
            ];
            $fila['ventas_totales'] = $fila['efectivo'] + $fila['tarjeta'] + $fila['credito'] + $fila['pedidos'];
            // Efectivo que entró menos el que salió ese día (sin el fondo con que se abrió).
            $fila['efectivo_neto'] = $fila['efectivo'] + $fila['pagos_clientes'] + $fila['entradas_caja'] - $fila['pagos_proveedores'] - $fila['salidas_caja'];
            foreach ($totales as $k => $v) {
                $totales[$k] = $v + $fila[$k];
            }
            $porDia[] = $fila;
        }
        $totales['num_ventas'] = (int) $totales['num_ventas'];

        $deptos = $scope(DB::table('venta_items')->join('ventas', 'ventas.id', '=', 'venta_items.venta_id'), 'ventas')
            ->leftJoin('productos', 'productos.id', '=', 'venta_items.producto_id')
            ->leftJoin('proveedores', 'proveedores.id', '=', 'productos.proveedor_id')
            ->whereBetween('ventas.created_at', $rango)->where('ventas.estado', '!=', 'cancelada')
            ->selectRaw('COALESCE(proveedores.nombre, "SIN PROVEEDOR") as nombre, SUM(venta_items.subtotal) as monto')
            ->groupBy('proveedores.id', 'proveedores.nombre')->orderByDesc('monto')->get()
            ->map(fn ($r) => ['nombre' => $r->nombre, 'monto' => (float) $r->monto])->values();

        return response()->json($totales + [
            'fecha_inicio'        => $desde,
            'fecha_fin'           => $hasta,
            'por_dia'             => $porDia,
            'pagos_clientes_otros' => (float) $abonosOtros->sum() + (float) $anticiposOtros->sum(),
            'pagos_proveedores_otros' => (float) $proveedoresOtros->sum(),
            'ventas_departamento' => $deptos,
        ]);
    }

    /**
     * Enlace público del corte. Guarda una COPIA de lo que ve quien lo comparte: el enlace no da
     * acceso a otros días ni cambia con las ventas que se registren o cancelen después.
     */
    public function compartir(Request $request)
    {
        $request->validate([
            'tipo'         => ['required', 'in:dia,periodo'],
            'fecha'        => ['required_if:tipo,dia', 'date_format:Y-m-d'],
            'fecha_inicio' => ['required_if:tipo,periodo', 'date_format:Y-m-d'],
            'fecha_fin'    => ['required_if:tipo,periodo', 'date_format:Y-m-d'],
            'cajero_id'    => ['nullable', 'integer'],
        ]);

        $respuesta = $request->tipo === 'dia' ? $this->hoy($request) : $this->periodo($request);
        if ($respuesta->getStatusCode() !== 200) {
            return $respuesta;
        }

        $empresaId  = (int) $request->user()->empresa_id;
        $sucursalId = app()->bound('sucursal_id') ? (int) app('sucursal_id') : null;
        $corte      = $respuesta->getData(true);
        if ($request->tipo === 'periodo') {
            $corte['cajero'] = $request->filled('cajero_id')
                ? (User::where('empresa_id', $empresaId)->whereKey($request->integer('cajero_id'))->value('name') ?? 'N/A')
                : 'TODOS';
        }

        $compartido = CorteCompartido::create([
            'empresa_id' => $empresaId,
            'user_id'    => $request->user()->id,
            'token'      => Str::random(48),
            'tipo'       => $request->tipo,
            'datos'      => [
                'corte'    => $corte,
                'negocio'  => app(WhatsAppService::class)->resolveConfiguredBusinessName($empresaId, $sucursalId) ?: Empresa::whereKey($empresaId)->value('nombre'),
                'sucursal' => $sucursalId ? Sucursal::whereKey($sucursalId)->value('nombre') : null,
            ],
            'expira_at'  => now()->addDays(CorteCompartido::DIAS_VIGENCIA),
        ]);

        return response()->json([
            'token'     => $compartido->token,
            'url'       => config('app.frontend_url') . '/corte/' . $compartido->token,
            'expira_at' => $compartido->expira_at,
        ], 201);
    }

    /** Público, sin sesión: solo lo guardado al compartir. */
    public function verCompartido(string $token)
    {
        $compartido = $this->buscarCompartido($token);
        $logo = $this->logoDe($compartido);

        return response()->json($compartido->datos + [
            'tipo'          => $compartido->tipo,
            'logo_url'      => $logo ? asset("storage/{$logo}") : null,
            'compartido_at' => $compartido->created_at,
            'expira_at'     => $compartido->expira_at,
        ])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    /** El mismo corte compartido, para guardar o imprimir. */
    public function pdfCompartido(string $token)
    {
        $compartido = $this->buscarCompartido($token);
        $datos = $compartido->datos;
        $corte = $datos['corte'];

        // Incrustado: DomPDF no sale a internet. Solo formatos que sabe dibujar.
        $logo = $this->logoDe($compartido);
        $mime = $logo ? Storage::disk('public')->mimeType($logo) : null;
        $logo = in_array($mime, ['image/png', 'image/jpeg', 'image/gif'], true)
            ? "data:{$mime};base64," . base64_encode(Storage::disk('public')->get($logo))
            : null;

        $nombre = $compartido->tipo === 'dia' ? "corte-{$corte['fecha']}" : "corte-{$corte['fecha_inicio']}-al-{$corte['fecha_fin']}";

        return Pdf::loadView('cortes.pdf', $datos + ['tipo' => $compartido->tipo, 'logo' => $logo, 'compartido' => $compartido])
            ->setPaper('letter')->setOption('isFontSubsettingEnabled', true)
            ->download("{$nombre}.pdf")
            ->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    private function buscarCompartido(string $token): CorteCompartido
    {
        return CorteCompartido::where('token', $token)->where('expira_at', '>', now())->first()
            ?? abort(404, 'Este enlace ya no está disponible.');
    }

    private function logoDe(CorteCompartido $compartido): ?string
    {
        return collect(Storage::disk('public')->files("config/{$compartido->empresa_id}"))
            ->first(fn ($f) => str_starts_with(basename($f), 'logo_'));
    }

    public function generar(Request $request)
    {
        $request->validate([
            'fecha'     => 'required|date',
            'cajero_id' => 'nullable',
        ]);

        return response()->json([
            'message' => 'Corte generado exitosamente',
            'id'      => uniqid('corte_'),
        ]);
    }

    public function ticket($id)
    {
        $corte = $this->hoy(request())->original;

        $html = '
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="utf-8">
            <title>Corte del Día</title>
            <style>
                body { font-family: monospace; width: 300px; margin: 0 auto; padding: 20px; }
                .center { text-align: center; }
                .bold { font-weight: bold; }
                .line { border-top: 1px dashed #000; margin: 10px 0; }
                table { width: 100%; border-collapse: collapse; }
                td { padding: 2px 0; }
                .right { text-align: right; }
            </style>
        </head>
        <body>
            <div class="center bold">CORTE DEL DIA</div>
            <div class="center">' . $corte['fecha'] . '</div>
            <div class="center">REALIZADO: ' . now()->format('d/m/Y h:i A') . '</div>
            <div class="line"></div>
            <div>CAJERO: ' . $corte['cajero'] . '</div>
            <div>CAJA: ' . $corte['caja'] . '</div>
            <div class="line"></div>

            <div class="bold">ENTRADAS DE EFECTIVO</div>
            <table>
                <tr><td>Inicio Caja:</td><td class="right">$' . number_format($corte['entradas_efectivo']['inicio_caja'], 2) . '</td></tr>
                <tr><td>Entrada Cambio:</td><td class="right">$' . number_format($corte['entradas_efectivo']['entrada_cambio'], 2) . '</td></tr>
                <tr><td class="bold">Total:</td><td class="right bold">$' . number_format($corte['entradas_efectivo']['total'], 2) . '</td></tr>
            </table>

            <div class="line"></div>
            <div class="bold">DINERO EN CAJA</div>
            <table>
                <tr><td>Ventas Efectivo: +</td><td class="right">$' . number_format($corte['dinero_caja']['pagos_efectivo'], 2) . '</td></tr>
                <tr><td>Entradas: +</td><td class="right">$' . number_format($corte['dinero_caja']['entradas_efectivo'], 2) . '</td></tr>
                <tr><td>Pagos Clientes: +</td><td class="right">$' . number_format($corte['dinero_caja']['pagos_clientes'], 2) . '</td></tr>
                <tr><td>Pago Proveedores: -</td><td class="right">$' . number_format($corte['dinero_caja']['pago_proveedores'], 2) . '</td></tr>
                <tr><td>Retiros y gastos: -</td><td class="right">$' . number_format($corte['dinero_caja']['salidas_caja'], 2) . '</td></tr>
                <tr><td class="bold">Total:</td><td class="right bold">$' . number_format($corte['dinero_caja']['total'], 2) . '</td></tr>
            </table>

            <div class="line"></div>
            <div class="bold">VENTAS DE CONTADO</div>
            <table>
                <tr><td>Efectivo:</td><td class="right">$' . number_format($corte['ventas_contado']['efectivo'], 2) . '</td></tr>
                <tr><td>Tarjeta:</td><td class="right">$' . number_format($corte['ventas_contado']['tarjeta'], 2) . '</td></tr>
                <tr><td class="bold">Total:</td><td class="right bold">$' . number_format($corte['ventas_contado']['total'], 2) . '</td></tr>
            </table>

            <div class="line"></div>
            <div class="bold">PAGOS DE CLIENTES</div>
            <div>Abonos y anticipos del día: $' . number_format($corte['pagos_clientes'], 2) . '</div>

            <div class="line"></div>
            <div class="bold">PAGOS A PROVEEDORES (SALIDAS)</div>
            <div>Total salidas: $' . number_format($corte['pagos_proveedores'], 2) . '</div>

            <div class="line"></div>
            <div class="bold">VENTAS POR DEPARTAMENTO</div>
            <table>';

        foreach ($corte['ventas_departamento'] as $item) {
            $html .= '<tr><td>' . ($item['nombre'] ?? '') . '</td><td class="right">$' . number_format($item['monto'] ?? 0, 2) . '</td></tr>';
        }

        $html .= '
            </table>
            <div class="line"></div>
            ' . (($corte['ventas_contado']['pedidos'] ?? 0) != 0 ? '<div class="center">Pedidos entregados (cobrados antes): $' . number_format($corte['ventas_contado']['pedidos'], 2) . '</div>' : '') . '
            <div class="center bold">VENTAS TOTALES: $' . number_format($corte['ventas_totales'], 2) . '</div>
            <div class="line"></div>
            <div class="center">*** FIN DEL CORTE ***</div>
        </body>
        </html>';

        return response()->json(['ticket_html' => $html]);
    }
}
