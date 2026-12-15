<?php

namespace App\Http\Controllers\Api;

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
    private function sucursalId(Request $request): ?int
    {
        if ($request->filled('sucursal_id')) {
            return (int) $request->sucursal_id;
        }
        return app()->bound('sucursal_id') ? (int) app('sucursal_id') : null;
    }

    /**
     * IDs de productos de la categoría filtrada (categoría ACTUAL del producto,
     * incluye borrados para no perder su historial). null = sin filtro.
     * venta_items no guarda categoría: si el negocio mueve productos a otra
     * categoría (ej. "Rezagados"), el reporte incluye también sus ventas previas.
     */
    private function productoIdsCategoria(Request $request): ?\Illuminate\Support\Collection
    {
        if (! $request->filled('categoria_id')) {
            return null;
        }
        return Producto::withTrashed()
            ->where('categoria_id', (int) $request->categoria_id)
            ->pluck('id');
    }

    public function general(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
            'categoria_id' => 'nullable|integer',
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Carbon::parse($request->fecha_inicio)->startOfDay() : Carbon::now()->startOfMonth();
        $fin        = $request->filled('fecha_fin')    ? Carbon::parse($request->fecha_fin)->endOfDay()      : Carbon::now()->endOfDay();
        $sucursalId = $this->sucursalId($request);

        $ventasQ = Venta::whereBetween('created_at', [$inicio, $fin])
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

        $totalVentas    = $ventas->count();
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
            $porTipo = fn ($tipo) => $items->filter(fn ($i) => ($tipoPorVenta[$i->venta_id] ?? null) === $tipo)->sum('subtotal');
            $ventasEfectivo = $porTipo('efectivo');
            $ventasTarjeta  = $porTipo('tarjeta');
            $ventasCredito  = $porTipo('credito');
        } else {
            $ventasEfectivo = $ventas->where('tipo_pago', 'efectivo')->sum('total');
            $ventasTarjeta  = $ventas->where('tipo_pago', 'tarjeta')->sum('total');
            $ventasCredito  = $ventas->where('tipo_pago', 'credito')->sum('total');
        }

        $productos = Producto::where('activo', true)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->when($catIds !== null, fn ($q) => $q->whereIn('id', $catIds))
            ->get();

        $valorInventario      = $productos->sum(fn ($p) => ($p->costo ?? 0) * ($p->stock ?? 0));
        $valorInventarioVenta = $productos->sum(fn ($p) => ($p->precio ?? 0) * ($p->stock ?? 0));
        $totalProductos       = $productos->sum('stock');
        $productosBajoStock   = $productos->filter(fn ($p) => $p->control_stock && $p->stock <= $p->stock_minimo)->count();
        $productosSinStock    = $productos->filter(fn ($p) => $p->control_stock && $p->stock <= 0)->count();

        $clientes = Cliente::where('activo', true)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get();

        $totalCredito      = $clientes->sum('saldo_credito');
        $clientesConDeuda  = $clientes->filter(fn ($c) => (float) $c->saldo_credito > 0)->count();

        $totalAbonos = Abono::whereBetween('created_at', [$inicio, $fin])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->sum('monto');

        $cajasCerradas = Caja::whereBetween('abierta_at', [$inicio, $fin])
            ->where('estado', 'cerrada')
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

        return response()->json([
            'periodo' => [
                'inicio' => $inicio->format('Y-m-d'),
                'fin'    => $fin->format('Y-m-d'),
            ],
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
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Carbon::parse($request->fecha_inicio)->startOfDay() : Carbon::now()->subDays(29)->startOfDay();
        $fin        = $request->filled('fecha_fin')    ? Carbon::parse($request->fecha_fin)->endOfDay()      : Carbon::now()->endOfDay();
        $sucursalId = $this->sucursalId($request);
        $catIds     = $this->productoIdsCategoria($request);

        // Por partidas: permite filtrar por categoría y sumar unidades. La partida
        // se crea en la misma transacción que la venta, así que su created_at es
        // el día de la venta. whereHas('venta') conserva el scope del tenant.
        $ventas = VentaItem::whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
                  ->when($sucursalId, fn ($q2) => $q2->where('sucursal_id', $sucursalId));
            })
            ->when($catIds !== null, fn ($q) => $q->whereIn('producto_id', $catIds))
            ->selectRaw('DATE(created_at) as fecha, COUNT(DISTINCT venta_id) as total, SUM(subtotal) as monto, SUM(cantidad) as unidades')
            ->groupBy('fecha')
            ->orderBy('fecha')
            ->get();

        // Sin filtro, el monto del día es el total cobrado de los tickets (incluye
        // descuentos a nivel venta), igual que antes.
        if ($catIds === null) {
            $totales = Venta::where('estado', '!=', 'cancelada')
                ->whereBetween('created_at', [$inicio, $fin])
                ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
                ->selectRaw('DATE(created_at) as fecha, SUM(total) as monto')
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
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Carbon::parse($request->fecha_inicio)->startOfDay() : Carbon::now()->startOfMonth()->startOfDay();
        $fin        = $request->filled('fecha_fin')    ? Carbon::parse($request->fecha_fin)->endOfDay()      : Carbon::now()->endOfDay();
        $limite     = $request->integer('limite', 10);
        $sucursalId = $this->sucursalId($request);
        $catIds     = $this->productoIdsCategoria($request);

        if ($catIds !== null) {
            return response()->json($this->productosDeCategoria($catIds, $inicio, $fin, $sucursalId));
        }

        $top = VentaItem::selectRaw('nombre_producto, SUM(cantidad) as total_vendido, SUM(subtotal) as total_ingreso, AVG(precio_unitario) as precio_promedio')
            ->whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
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
            ]);

        return response()->json($top);
    }

    /**
     * Con filtro de categoría: TODOS los productos de la categoría (también los
     * que no se vendieron, que son justo los que interesan en "rezagados"), con
     * su stock actual y lo vendido en el periodo.
     */
    private function productosDeCategoria($catIds, Carbon $inicio, Carbon $fin, ?int $sucursalId): array
    {
        $vendidos = VentaItem::whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
                  ->when($sucursalId, fn ($q2) => $q2->where('sucursal_id', $sucursalId));
            })
            ->whereIn('producto_id', $catIds)
            ->selectRaw('producto_id, SUM(cantidad) as total_vendido, SUM(subtotal) as total_ingreso, AVG(precio_unitario) as precio_promedio, MAX(created_at) as ultima_venta')
            ->groupBy('producto_id')
            ->get()
            ->keyBy('producto_id');

        return Producto::whereIn('id', $catIds)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get()
            ->map(function ($p) use ($vendidos) {
                $v = $vendidos->get($p->id);
                return [
                    'producto_id'     => $p->id,
                    'producto'        => $p->nombre,
                    'vendidos'        => (int) ($v->total_vendido ?? 0),
                    'ingreso'         => (float) ($v->total_ingreso ?? 0),
                    'precio_promedio' => (float) round($v->precio_promedio ?? $p->precio, 2),
                    'stock'           => (int) $p->stock,
                    'ultima_venta'    => $v?->ultima_venta ? Carbon::parse($v->ultima_venta)->format('Y-m-d') : null,
                ];
            })
            ->sortByDesc('vendidos')
            ->values()
            ->all();
    }

    public function categoriasReporte(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Carbon::parse($request->fecha_inicio)->startOfDay() : Carbon::now()->startOfMonth()->startOfDay();
        $fin        = $request->filled('fecha_fin')    ? Carbon::parse($request->fecha_fin)->endOfDay()      : Carbon::now()->endOfDay();
        $sucursalId = $this->sucursalId($request);

        // venta_items no tiene categoria_id (antes esta consulta tronaba con 500):
        // se agrupa por la categoría actual del producto.
        $items = VentaItem::whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
                  ->when($sucursalId, fn ($q2) => $q2->where('sucursal_id', $sucursalId));
            })
            ->selectRaw('producto_id, SUM(cantidad) as total_vendido, SUM(subtotal) as total_ingreso')
            ->groupBy('producto_id')
            ->get();

        $categoriaDe = Producto::withTrashed()->whereIn('id', $items->pluck('producto_id'))->pluck('categoria_id', 'id');

        $categorias = $items
            ->groupBy(fn ($i) => $categoriaDe[$i->producto_id] ?? null)
            ->filter(fn ($_, $cat) => $cat !== '' && $cat !== null)
            ->map(fn ($grupo, $cat) => [
                'categoria_id' => (int) $cat,
                'vendidos'     => (int) $grupo->sum('total_vendido'),
                'ingreso'      => (float) $grupo->sum('total_ingreso'),
            ])
            ->sortByDesc('ingreso')
            ->values();

        return response()->json($categorias);
    }

    public function stockBajo(Request $request)
    {
        $sucursalId = $this->sucursalId($request);

        $productos = Producto::where('activo', true)
            ->where('control_stock', true)
            ->whereColumn('stock', '<=', 'stock_minimo')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderBy('stock')
            ->with('categoria')
            ->get()
            ->map(fn ($p) => [
                'id'       => $p->id,
                'nombre'   => $p->nombre,
                'stock'    => (int) $p->stock,
                'minimo'   => (int) $p->stock_minimo,
                'categoria' => $p->categoria?->nombre,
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
                'minimo' => (int) $p->stock_minimo,
                'precio' => (float) $p->precio,
            ]);

        return response()->json([
            'bajo_stock' => $productos,
            'sin_stock'  => $sinStock,
        ]);
    }
}
