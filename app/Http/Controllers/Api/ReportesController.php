<?php

namespace App\Http\Controllers\Api;

use App\Services\InventarioService;
use App\Support\Fechas;
use App\Models\Venta;
use App\Models\VentaItem;
use App\Models\Producto;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Abono;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ReportesController extends Controller
{
    /** Fecha de la venta de cada partida (no `venta_items.created_at`, que es la de captura). */
    private const FECHA_VENTA = '(SELECT vfv.created_at FROM ventas vfv WHERE vfv.id = venta_items.venta_id)';

    private function sucursalId(Request $request): ?int
    {
        if ($request->filled('sucursal_id')) {
            return (int) $request->sucursal_id;
        }
        return app()->bound('sucursal_id') ? (int) app('sucursal_id') : null;
    }

    /** Filtro por empleado: quien registró la venta (`ventas.user_id`). null = todos. */
    private function empleadoId(Request $request): ?int
    {
        $request->validate(['user_id' => 'nullable|integer']);

        return $request->filled('user_id') ? (int) $request->user_id : null;
    }

    /** Empleados con ventas en el negocio, para el filtro de Ventas y Reportes (no exige `ver usuarios`). */
    public function empleados(Request $request)
    {
        abort_unless($request->user()->canAny(['ver ventas', 'ver reportes']), 403);

        return response()->json(['data' => \App\Models\User::query()
            ->where('empresa_id', $request->user()->empresa_id)
            ->whereIn('id', Venta::query()->select('user_id'))
            ->orderBy('name')->get(['id', 'name'])]);
    }

    /**
     * IDs de productos del filtro de catálogo: categoría y/o marca (ACTUALES del
     * producto, incluye borrados para no perder su historial). null = sin filtro.
     * venta_items no guarda categoría ni marca: si el negocio mueve productos a otra
     * (ej. "Rezagados"), el reporte incluye también sus ventas previas.
     */
    private function productoIdsCategoria(Request $request): ?\Illuminate\Support\Collection
    {
        if (! $request->filled('categoria_id') && ! $request->filled('marca_id')) {
            return null;
        }
        return Producto::withTrashed()
            ->when($request->filled('categoria_id'), fn ($q) => $q->where('categoria_id', (int) $request->categoria_id))
            ->when($request->filled('marca_id'), fn ($q) => $q->where('marca_id', (int) $request->marca_id))
            ->pluck('id');
    }

    /** Valor del inventario día por día y qué lo movió: compras, productos nuevos, ventas y otros. */
    public function evolucionInventario(Request $request, \App\Services\EvolucionInventarioService $service)
    {
        $data = $request->validate([
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin'    => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'sucursal_id'  => ['nullable', 'integer'],
        ]);

        return response()->json(['data' => $service->evolucion((int) app('tenant_id'), $this->sucursalId($request), $data['fecha_inicio'], $data['fecha_fin'])]);
    }

    public function general(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
            'categoria_id' => 'nullable|integer',
            'marca_id'     => 'nullable|integer',
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Fechas::inicioDia($request->fecha_inicio) : Fechas::inicioMes();
        $fin        = $request->filled('fecha_fin')    ? Fechas::finDia($request->fecha_fin)      : Fechas::finDia();
        $sucursalId = $this->sucursalId($request);
        $empleado   = $this->empleadoId($request);

        $ventasQ = Venta::whereBetween('created_at', [$inicio, $fin])
            ->when($empleado, fn ($q) => $q->where('user_id', $empleado))
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId));

        $catIds = $this->productoIdsCategoria($request);
        if ($catIds !== null) {
            // Solo ventas que incluyen productos de la categoría.
            $ventasQ->whereHas('items', fn ($q) => $q->whereIn('producto_id', $catIds));
        }

        $ventas           = (clone $ventasQ)->where('estado', '!=', 'cancelada')->get();
        $ventasCanceladas = (clone $ventasQ)->where('estado', 'cancelada')->get();

        $items = VentaItem::whereIn('venta_id', $ventas->pluck('id'))
            ->when($catIds !== null, fn ($q) => $q->whereIn('producto_id', $catIds))
            ->get();

        $totalVentas    = $ventas->whereNull('devolucion_de_id')->count(); // las devoluciones restan dinero, no son ventas
        $numCanceladas  = $ventasCanceladas->count();
        $unidadesVendidas = (int) $items->sum('cantidad');

        if ($catIds !== null) {
            // Con categoría, los montos salen de las partidas de esa categoría, no
            // del total del ticket (que puede traer productos de otras).
            $totalIngresos  = $items->sum('subtotal');
            $totalCancelado = VentaItem::whereIn('venta_id', $ventasCanceladas->pluck('id'))
                ->whereIn('producto_id', $catIds)->sum('subtotal');
        } else {
            $totalIngresos  = $ventas->sum('total');
            $totalCancelado = $ventasCanceladas->sum('total');
        }

        $totalCosto = $items->sum(fn ($item) => ($item->costo_unitario ?? 0) * $item->cantidad);

        $gananciaNeta  = (float) $totalIngresos - $totalCosto;
        $margen        = $totalIngresos > 0 ? ($gananciaNeta / $totalIngresos) * 100 : 0;
        $ticketPromedio = $totalVentas > 0 ? $totalIngresos / $totalVentas : 0;

        if ($catIds !== null) {
            $tipoPorVenta = $ventas->pluck('tipo_pago', 'id');
            // Partidas de una venta mixta: en proporción a lo que se pagó con cada método.
            $mixtas = \App\Models\Pago::whereIn('venta_id', $ventas->where('tipo_pago', 'mixto')->pluck('id'))->get()->groupBy('venta_id');
            $parte = function (int $ventaId, string $tipo) use ($tipoPorVenta, $mixtas) {
                if (($tipoPorVenta[$ventaId] ?? null) !== 'mixto') {
                    return ($tipoPorVenta[$ventaId] ?? null) === $tipo ? 1 : 0;
                }
                $pagos = $mixtas->get($ventaId) ?? collect();
                $suma = (float) $pagos->sum('monto');

                return $suma != 0 ? (float) $pagos->where('metodo', $tipo)->sum('monto') / $suma : 0;
            };
            $porTipo = fn ($tipo) => round($items->sum(fn ($i) => (float) $i->subtotal * $parte($i->venta_id, $tipo)), 2);
            $ventasEfectivo = $porTipo('efectivo');
            $ventasTarjeta  = $porTipo('tarjeta');
            $ventasCredito  = $porTipo('credito');
        } else {
            // Las mixtas se reparten por sus pagos; antes no aparecían en ningún método.
            $mixtas = \App\Models\Pago::whereIn('venta_id', $ventas->where('tipo_pago', 'mixto')->pluck('id'))->get();
            $porMetodo = fn ($m) => $ventas->where('tipo_pago', $m)->sum('total') + $mixtas->where('metodo', $m)->sum('monto');
            $ventasEfectivo = $porMetodo('efectivo');
            $ventasTarjeta  = $porMetodo('tarjeta');
            $ventasCredito  = $porMetodo('credito');
        }

        $productos = Producto::where('activo', true)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->when($catIds !== null, fn ($q) => $q->whereIn('id', $catIds))
            ->get();

        $valorInventario      = $productos->sum(fn ($p) => ($p->costo ?? 0) * ($p->stock ?? 0));
        $valorInventarioVenta = $productos->sum(fn ($p) => ($p->precio ?? 0) * ($p->stock ?? 0));
        $totalProductos       = $productos->sum('stock');
        $minimoGeneral        = InventarioService::stockMinimoGeneral();
        // Los agotados se cuentan solo en `sin_stock`, no también en `bajo_stock`.
        $productosBajoStock   = $productos->filter(fn ($p) => $p->control_stock && $p->esStockBajo($minimoGeneral))->count();
        $productosSinStock    = $productos->filter(fn ($p) => $p->control_stock && $p->stock <= 0)->count();

        $clientes = Cliente::where('activo', true)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get();

        $totalCredito      = $clientes->sum('saldo_credito');
        $clientesConDeuda  = $clientes->filter(fn ($c) => (float) $c->saldo_credito > 0)->count();

        // Los abonos no guardan quién los recibió: no se filtran por empleado.
        $totalAbonos = Abono::whereBetween('created_at', [$inicio, $fin])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->sum('monto');

        $cajasCerradas = Caja::whereBetween('abierta_at', [$inicio, $fin])
            ->where('estado', 'cerrada')
            ->when($empleado, fn ($q) => $q->where('user_id', $empleado))
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get();

        $cajas = $cajasCerradas->map(fn ($caja) => [
            'id'               => $caja->id,
            'usuario'          => $caja->user?->name,
            'abierta'          => $caja->abierta_at?->format('Y-m-d H:i'),
            'cerrada'          => $caja->cerrada_at?->format('Y-m-d H:i'),
            'cerrada_por'      => $caja->cerradaPor?->name,
            'fondo_inicial'    => (float) $caja->fondo_inicial,
            'efectivo_contado' => (float) $caja->efectivo_contado,
            'diferencia'       => (float) $caja->diferencia,
        ])->values()->all();

        $periodoInicio = $inicio->copy()->setTimezone(Fechas::tz())->format('Y-m-d');
        $periodoFin    = $fin->copy()->setTimezone(Fechas::tz())->format('Y-m-d');
        // Meta de venta del periodo: solo sin filtro de categoría, marca o empleado (la meta es del total vendido)
        // y para la sucursal activa (la meta se configura por sucursal).
        $sinFiltro = !$request->filled('categoria_id') && !$request->filled('marca_id') && ! $empleado;
        $mismaSucursal = !$request->filled('sucursal_id') || (app()->bound('sucursal_id') && (int) app('sucursal_id') === $sucursalId);
        $meta = $sinFiltro && $mismaSucursal
            ? app(\App\Services\MetaVentaService::class)->periodo($periodoInicio, $periodoFin, (float) $totalIngresos)
            : null;

        return response()->json([
            'periodo' => [
                'inicio' => $periodoInicio,
                'fin'    => $periodoFin,
            ],
            'meta'    => $meta,
            'ventas' => [
                'total'           => $totalVentas,
                'ingresos'        => (float) $totalIngresos,
                'ticket_promedio' => (float) $ticketPromedio,
                'canceladas'      => $numCanceladas,
                'monto_cancelado' => (float) $totalCancelado,
                'unidades'        => $unidadesVendidas,
            ],
            'ganancias' => [
                'ingresos'           => (float) $totalIngresos,
                'costo_ventas'       => (float) $totalCosto,
                'ganancia_neta'      => (float) $gananciaNeta,
                'margen_porcentaje'  => round($margen, 1),
            ],
            'por_pago' => [
                'efectivo' => (float) $ventasEfectivo,
                'tarjeta'  => (float) $ventasTarjeta,
                'credito'  => (float) $ventasCredito,
            ],
            'inventario' => [
                'valor_costo'        => (float) $valorInventario,
                'valor_venta'        => (float) $valorInventarioVenta,
                'ganancia_potencial' => (float) $valorInventarioVenta - $valorInventario,
                'unidades'           => (int) $totalProductos,
                'bajo_stock'         => $productosBajoStock,
                'sin_stock'          => $productosSinStock,
            ],
            'creditos' => [
                'clientes_con_deuda' => $clientesConDeuda,
                'total_deuda'        => (float) $totalCredito,
                'abonos_periodo'     => (float) $totalAbonos,
            ],
            'cajas' => $cajas,
        ]);
    }

    public function ventasPorDia(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
            'categoria_id' => 'nullable|integer',
            'marca_id'     => 'nullable|integer',
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Fechas::inicioDia($request->fecha_inicio) : Fechas::haceDias(29);
        $fin        = $request->filled('fecha_fin')    ? Fechas::finDia($request->fecha_fin)      : Fechas::finDia();
        $sucursalId = $this->sucursalId($request);
        $empleado   = $this->empleadoId($request);
        $catIds     = $this->productoIdsCategoria($request);

        // Por partidas: permite filtrar por categoría y sumar unidades. El día es el
        // de la VENTA (`ventas.created_at`), no el de la partida: en ventas de días
        // anteriores capturadas después la partida tiene la fecha de captura.
        // whereHas('venta') conserva el scope del tenant.
        $ventas = VentaItem::whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId, $empleado) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
                  ->when($empleado, fn ($q2) => $q2->where('user_id', $empleado))
                  ->when($sucursalId, fn ($q2) => $q2->where('sucursal_id', $sucursalId));
            })
            ->when($catIds !== null, fn ($q) => $q->whereIn('producto_id', $catIds))
            ->selectRaw(Fechas::sqlDia(self::FECHA_VENTA).' as fecha, COUNT(DISTINCT CASE WHEN origen_item_id IS NULL THEN venta_id END) as total, SUM(subtotal) as monto, SUM(cantidad) as unidades')
            ->groupBy('fecha')
            ->orderBy('fecha')
            ->get();

        // Sin filtro, el monto del día es el total cobrado de los tickets (incluye
        // descuentos a nivel venta), igual que antes.
        if ($catIds === null) {
            $totales = Venta::where('estado', '!=', 'cancelada')
                ->whereBetween('created_at', [$inicio, $fin])
                ->when($empleado, fn ($q) => $q->where('user_id', $empleado))
                ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
                ->selectRaw(Fechas::sqlDia('created_at').' as fecha, SUM(total) as monto')
                ->groupBy('fecha')
                ->pluck('monto', 'fecha');
            $ventas->each(function ($v) use ($totales) {
                if (isset($totales[$v->fecha])) {
                    $v->monto = $totales[$v->fecha];
                }
            });
        }

        return response()->json($ventas->map(fn ($v) => [
            'fecha'    => $v->fecha,
            'total'    => (int) $v->total,
            'monto'    => (float) $v->monto,
            'unidades' => (int) $v->unidades,
        ])->values());
    }

    public function productosTop(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
            'limite'       => 'nullable|integer|min:1|max:50',
            'categoria_id' => 'nullable|integer',
            'marca_id'     => 'nullable|integer',
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Fechas::inicioDia($request->fecha_inicio) : Fechas::inicioMes();
        $fin        = $request->filled('fecha_fin')    ? Fechas::finDia($request->fecha_fin)      : Fechas::finDia();
        $limite     = $request->integer('limite', 10);
        $sucursalId = $this->sucursalId($request);
        $empleado   = $this->empleadoId($request);
        $catIds     = $this->productoIdsCategoria($request);

        if ($catIds !== null) {
            return response()->json($this->productosDeCategoria($catIds, $inicio, $fin, $sucursalId, $empleado));
        }

        $top = VentaItem::selectRaw('nombre_producto, SUM(cantidad) as total_vendido, SUM(subtotal) as total_ingreso, AVG(precio_unitario) as precio_promedio, MAX(CASE WHEN producto_id IS NULL THEN 1 ELSE 0 END) as libre')
            ->whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId, $empleado) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
                  ->when($empleado, fn ($q2) => $q2->where('user_id', $empleado))
                  ->when($sucursalId, fn ($q2) => $q2->where('sucursal_id', $sucursalId));
            })
            ->groupBy('nombre_producto')
            ->orderByDesc('total_ingreso')
            ->limit($limite)
            ->get()
            ->map(fn ($item) => [
                'producto'       => $item->nombre_producto,
                'vendidos'       => (int) $item->total_vendido,
                'ingreso'        => (float) $item->total_ingreso,
                'precio_promedio' => (float) round($item->precio_promedio, 2),
                'libre'          => (bool) $item->libre, // venta libre (sin producto del catálogo)
            ]);

        return response()->json($top);
    }

    /**
     * Con filtro de categoría: TODOS los productos de la categoría (también los
     * que no se vendieron, que son justo los que interesan en "rezagados"), con
     * su stock actual y lo vendido en el periodo.
     */
    private function productosDeCategoria($catIds, Carbon $inicio, Carbon $fin, ?int $sucursalId, ?int $empleado): array
    {
        $vendidos = VentaItem::whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId, $empleado) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
                  ->when($empleado, fn ($q2) => $q2->where('user_id', $empleado))
                  ->when($sucursalId, fn ($q2) => $q2->where('sucursal_id', $sucursalId));
            })
            ->whereIn('producto_id', $catIds)
            ->selectRaw('producto_id, SUM(cantidad) as total_vendido, SUM(subtotal) as total_ingreso, AVG(precio_unitario) as precio_promedio, MAX('.self::FECHA_VENTA.') as ultima_venta')
            ->groupBy('producto_id')
            ->get()
            ->keyBy('producto_id');

        return Producto::whereIn('id', $catIds)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get()
            ->tap(fn ($todos) => \App\Services\KitService::enriquecer($todos))
            ->map(function ($p) use ($vendidos) {
                $v = $vendidos->get($p->id);
                return [
                    'producto_id'     => $p->id,
                    'producto'        => $p->nombre,
                    'vendidos'        => (int) ($v->total_vendido ?? 0),
                    'ingreso'         => (float) ($v->total_ingreso ?? 0),
                    'precio_promedio' => (float) round($v->precio_promedio ?? $p->precio, 2),
                    'stock'           => (int) $p->stock,
                    'ultima_venta'    => $v?->ultima_venta ? Carbon::parse($v->ultima_venta, 'UTC')->setTimezone(Fechas::tz())->format('Y-m-d') : null,
                ];
            })
            ->sortByDesc('vendidos')
            ->values()
            ->all();
    }

    public function categoriasReporte(Request $request)
    {
        return $this->agrupadoPorCatalogo($request, 'categoria_id');
    }

    /** Ventas del periodo agrupadas por la marca actual del producto (igual que categorías). */
    public function marcasReporte(Request $request)
    {
        return $this->agrupadoPorCatalogo($request, 'marca_id');
    }

    private function agrupadoPorCatalogo(Request $request, string $columna)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Fechas::inicioDia($request->fecha_inicio) : Fechas::inicioMes();
        $fin        = $request->filled('fecha_fin')    ? Fechas::finDia($request->fecha_fin)      : Fechas::finDia();
        $sucursalId = $this->sucursalId($request);
        $empleado   = $this->empleadoId($request);

        // venta_items no tiene categoria_id (antes esta consulta tronaba con 500):
        // se agrupa por la categoría actual del producto.
        $items = VentaItem::whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId, $empleado) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
                  ->when($empleado, fn ($q2) => $q2->where('user_id', $empleado))
                  ->when($sucursalId, fn ($q2) => $q2->where('sucursal_id', $sucursalId));
            })
            ->selectRaw('producto_id, SUM(cantidad) as total_vendido, SUM(subtotal) as total_ingreso')
            ->groupBy('producto_id')
            ->get();

        $categoriaDe = Producto::withTrashed()->whereIn('id', $items->pluck('producto_id'))->pluck($columna, 'id');

        $categorias = $items
            ->groupBy(fn ($i) => $categoriaDe[$i->producto_id] ?? null)
            ->filter(fn ($_, $cat) => $cat !== '' && $cat !== null)
            ->map(fn ($grupo, $cat) => [
                $columna       => (int) $cat,
                'vendidos'     => (int) $grupo->sum('total_vendido'),
                'ingreso'      => (float) $grupo->sum('total_ingreso'),
            ])
            ->sortByDesc('ingreso')
            ->values();

        return response()->json($categorias);
    }

    /**
     * Lo más vendido del periodo: producto con más piezas, producto que más dinero dejó,
     * categoría y marca estrella (por dinero, usando la categoría/marca ACTUAL del producto),
     * cada uno con su % del total vendido en partidas. Lo usan Reportes y el Dashboard.
     */
    public function estrellas(Request $request)
    {
        abort_unless($request->user()->canAny(['ver reportes', 'ver dashboard']), 403);
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Fechas::inicioDia($request->fecha_inicio) : Fechas::inicioMes();
        $fin        = $request->filled('fecha_fin')    ? Fechas::finDia($request->fecha_fin)      : Fechas::finDia();
        $sucursalId = $this->sucursalId($request);
        $empleado   = $this->empleadoId($request);

        $items = VentaItem::whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId, $empleado) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
                  ->when($empleado, fn ($q2) => $q2->where('user_id', $empleado))
                  ->when($sucursalId, fn ($q2) => $q2->where('sucursal_id', $sucursalId));
            })
            ->selectRaw('producto_id, MAX(nombre_producto) as nombre, SUM(cantidad) as piezas, SUM(subtotal) as ingreso')
            ->groupBy('producto_id')
            ->get();

        $totalPiezas  = (float) $items->sum('piezas');
        $totalIngreso = (float) $items->sum('ingreso');
        $pct = fn ($v, $t) => $t > 0 ? round($v * 100 / $t, 1) : 0;

        $producto = function (?VentaItem $i, string $campo, float $total) use ($pct) {
            return $i ? [
                'id' => $i->producto_id, 'nombre' => $i->nombre,
                'piezas' => (float) $i->piezas, 'ingreso' => round((float) $i->ingreso, 2),
                'porcentaje' => $pct((float) $i->{$campo}, $total),
            ] : null;
        };

        $productos = Producto::withTrashed()->whereIn('id', $items->pluck('producto_id')->filter())
            ->with(['categoria:id,nombre', 'marca:id,nombre'])->get(['id', 'categoria_id', 'marca_id'])->keyBy('id');

        $grupo = function (string $relacion) use ($items, $productos, $pct, $totalIngreso) {
            $mejor = $items->groupBy(fn ($i) => $productos->get($i->producto_id)?->{$relacion}?->id)
                ->filter(fn ($_, $k) => $k !== '' && $k !== null)
                ->map(fn ($g, $k) => ['id' => (int) $k, 'nombre' => $productos->get($g->first()->producto_id)->{$relacion}->nombre,
                    'piezas' => (float) $g->sum('piezas'), 'ingreso' => round((float) $g->sum('ingreso'), 2), 'productos' => $g->count()])
                ->sortByDesc('ingreso')->first();

            return $mejor ? $mejor + ['porcentaje' => $pct($mejor['ingreso'], $totalIngreso)] : null;
        };

        return response()->json([
            'periodo'          => [
                'inicio' => $inicio->copy()->setTimezone(Fechas::tz())->format('Y-m-d'),
                'fin'    => $fin->copy()->setTimezone(Fechas::tz())->format('Y-m-d'),
            ],
            'total_piezas'     => $totalPiezas,
            'total_ingreso'    => round($totalIngreso, 2),
            // El producto estrella es del catálogo: las ventas libres (sin producto) se agrupan juntas y no cuentan.
            'producto_piezas'  => $producto($items->whereNotNull('producto_id')->sortByDesc('piezas')->first(), 'piezas', $totalPiezas),
            'producto_ingreso' => $producto($items->whereNotNull('producto_id')->sortByDesc('ingreso')->first(), 'ingreso', $totalIngreso),
            'categoria'        => $grupo('categoria'),
            'marca'            => $grupo('marca'),
        ]);
    }

    public function stockBajo(Request $request)
    {
        $minimoGeneral = InventarioService::stockMinimoGeneral();
        $sucursalId = $this->sucursalId($request);

        $productos = Producto::where('activo', true)
            ->where('control_stock', true)
            ->stockBajo($minimoGeneral)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderBy('stock')
            ->with(['categoria', 'marca'])
            ->get()
            ->map(fn ($p) => [
                'id'       => $p->id,
                'nombre'   => $p->nombre,
                'stock'    => (int) $p->stock,
                'minimo'   => $p->stockMinimoEfectivo($minimoGeneral),
                'categoria' => $p->categoria?->nombre,
                'marca'    => $p->marca?->nombre,
                'precio'   => (float) $p->precio,
            ]);

        $sinStock = Producto::where('activo', true)
            ->where('control_stock', true)
            ->where('stock', '<=', 0)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderBy('nombre')
            ->get()
            ->map(fn ($p) => [
                'id'     => $p->id,
                'nombre' => $p->nombre,
                'stock'  => 0,
                'minimo' => $p->stockMinimoEfectivo($minimoGeneral),
                'precio' => (float) $p->precio,
            ]);

        return response()->json([
            'bajo_stock' => $productos,
            'sin_stock'  => $sinStock,
        ]);
    }
}
