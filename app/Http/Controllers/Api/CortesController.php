<?php

namespace App\Http\Controllers\Api;

use App\Support\Fechas;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
        $caja = $cajaQuery->latest('abierta_at')->first();

        $fondoInicial = $caja ? (float) $caja->fondo_inicial : 0;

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

        $abonosQuery = DB::table('abonos')->whereBetween('created_at', $rango);
        if ($empresaId) {
            $abonosQuery->where('empresa_id', $empresaId);
        }
        if ($sucursalId) {
            $abonosQuery->where('sucursal_id', $sucursalId);
        }
        $pagosClientes = $abonosQuery->sum('monto');

        $pagosProveedores = 0;
        if (DB::getSchemaBuilder()->hasTable('pagos_proveedores')) {
            $ppQuery = DB::table('pagos_proveedores')->whereBetween('created_at', $rango);
            if ($empresaId) {
                $ppQuery->where('empresa_id', $empresaId);
            }
            if ($sucursalId) {
                $ppQuery->where('sucursal_id', $sucursalId);
            }
            $pagosProveedores = $ppQuery->sum('monto');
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
        $totalDineroCaja = $fondoInicial + $entradaCambio + $totalEfectivo + $pagosClientes - $pagosProveedores - $salidasCaja;

        return response()->json([
            'id'         => null,
            'fecha'      => $fecha,
            'hora'       => now()->format('h:i A'),
            'num_ventas' => $ventas->count(),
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
                'pagos_clientes'    => $pagosClientes,
                'pago_proveedores'  => $pagosProveedores,
                'salidas_caja'      => $salidasCaja,
                'total'             => $totalDineroCaja,
            ],
            'ventas_contado' => [
                'efectivo' => $totalEfectivo,
                'tarjeta'  => $totalTarjeta,
                'vales'    => 0.00,
                'credito'  => $totalCredito,
                'total'    => $totalEfectivo + $totalTarjeta,
            ],
            'ventas_credito' => [
                'total' => $totalCredito,
            ],
            'ventas_departamento' => $ventasPorDepto,
            'pagos_clientes'      => $pagosClientes,
            'pagos_proveedores'   => $pagosProveedores,
            'ventas_totales'      => $totalEfectivo + $totalTarjeta + $totalCredito,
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
            ->selectRaw($dia('ventas.created_at').' as fecha, COUNT(*) as n')
            ->groupBy('fecha')->pluck('n', 'fecha');

        $pagos = $scope(DB::table('pagos')->join('ventas', 'ventas.id', '=', 'pagos.venta_id'), 'ventas')
            ->whereBetween('ventas.created_at', $rango)->where('ventas.estado', '!=', 'cancelada')
            ->selectRaw($dia('ventas.created_at').' as fecha, pagos.metodo, SUM(pagos.monto) as total')
            ->groupBy('fecha', 'pagos.metodo')->get();

        $porDiaSimple = fn ($q, string $t) => $q->whereBetween("$t.created_at", $rango)
            ->selectRaw($dia("$t.created_at").' as fecha, SUM(monto) as total')
            ->groupBy('fecha')->pluck('total', 'fecha');

        $abonos = $porDiaSimple($scope(DB::table('abonos'), 'abonos', false), 'abonos');
        $proveedores = DB::getSchemaBuilder()->hasTable('pagos_proveedores')
            ? $porDiaSimple($scope(DB::table('pagos_proveedores'), 'pagos_proveedores', false), 'pagos_proveedores')
            : collect();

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
        $totales = array_fill_keys(['num_ventas', 'efectivo', 'tarjeta', 'credito', 'ventas_totales', 'pagos_clientes', 'pagos_proveedores', 'entradas_caja', 'salidas_caja', 'efectivo_neto'], 0.0);
        for ($d = \Illuminate\Support\Carbon::parse($desde); $d->toDateString() <= $hasta; $d->addDay()) {
            $f = $d->toDateString();
            $metodo = fn (string $m) => (float) ($pagos->first(fn ($p) => $p->fecha === $f && $p->metodo === $m)->total ?? 0);
            $fila = [
                'fecha'             => $f,
                'num_ventas'        => (int) ($ventas[$f] ?? 0),
                'efectivo'          => $metodo('efectivo'),
                'tarjeta'           => $metodo('tarjeta'),
                'credito'           => $metodo('credito'),
                'pagos_clientes'    => (float) ($abonos[$f] ?? 0),
                'pagos_proveedores' => (float) ($proveedores[$f] ?? 0),
                'entradas_caja'     => (float) ($entradas[$f] ?? 0),
                'salidas_caja'      => (float) ($salidas[$f] ?? 0),
            ];
            $fila['ventas_totales'] = $fila['efectivo'] + $fila['tarjeta'] + $fila['credito'];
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
            'ventas_departamento' => $deptos,
        ]);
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
            <div>Abonos del día: $' . number_format($corte['pagos_clientes'], 2) . '</div>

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
            <div class="center bold">VENTAS TOTALES: $' . number_format($corte['ventas_totales'], 2) . '</div>
            <div class="line"></div>
            <div class="center">*** FIN DEL CORTE ***</div>
        </body>
        </html>';

        return response()->json(['ticket_html' => $html]);
    }
}
