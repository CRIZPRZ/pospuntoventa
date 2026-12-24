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

        // Con "Este año" son miles de filas: sin modelos (toBase) y con los ids escritos en la
        // consulta (whereIntegerInRaw), porque MySQL no acepta más de 65,535 parámetros.
        $columnas         = ['id', 'total', 'tipo_pago', 'devolucion_de_id'];
        $ventas           = (clone $ventasQ)->where('estado', '!=', 'cancelada')->toBase()->get($columnas);
        $ventasCanceladas = (clone $ventasQ)->where('estado', 'cancelada')->toBase()->get($columnas);

        $items = VentaItem::whereIntegerInRaw('venta_id', $ventas->pluck('id'))
            ->when($catIds !== null, fn ($q) => $q->whereIn('producto_id', $catIds))
            ->toBase()->get(['venta_id', 'cantidad', 'costo_unitario', 'subtotal']);

        $totalVentas    = $ventas->whereNull('devolucion_de_id')->count(); // las devoluciones restan dinero, no son ventas
        $numCanceladas  = $ventasCanceladas->count();
        $unidadesVendidas = (int) $items->sum('cantidad');

        if ($catIds !== null) {
            // Con categoría, los montos salen de las partidas de esa categoría, no
            // del total del ticket (que puede traer productos de otras).
            $totalIngresos  = $items->sum('subtotal');
            $totalCancelado = VentaItem::whereIntegerInRaw('venta_id', $ventasCanceladas->pluck('id'))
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
            $mixtas = \App\Models\Pago::whereIntegerInRaw('venta_id', $ventas->where('tipo_pago', 'mixto')->pluck('id'))->get()->groupBy('venta_id');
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
            $mixtas = \App\Models\Pago::whereIntegerInRaw('venta_id', $ventas->where('tipo_pago', 'mixto')->pluck('id'))->get();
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
            ->selectRaw(Fechas::sqlDia(self::FECHA_VENTA).' as fecha, COUNT(DISTINCT CASE WHEN origen_item_id IS NULL THEN venta_id END) as total, SUM(subtotal) as monto, SUM(cantidad) as unidades, SUM(COALESCE(costo_unitario, 0) * cantidad) as costo')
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
            'ganancia' => round((float) $v->monto - (float) $v->costo, 2),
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

    /**
     * Ventas y ganancia por partidas, de mayor a menor ingreso. Lo que no tiene categoría o
     * marca (y las ventas libres) va junto con id null, para que la suma cuadre con lo vendido.
     */
    private function agrupadoPorCatalogo(Request $request, string $columna)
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
        $catIds     = $this->productoIdsCategoria($request);

        // venta_items no tiene categoria_id (antes esta consulta tronaba con 500):
        // se agrupa por la categoría actual del producto.
        $items = VentaItem::whereHas('venta', function ($q) use ($inicio, $fin, $sucursalId, $empleado) {
                $q->where('estado', '!=', 'cancelada')
                  ->whereBetween('created_at', [$inicio, $fin])
                  ->when($empleado, fn ($q2) => $q2->where('user_id', $empleado))
                  ->when($sucursalId, fn ($q2) => $q2->where('sucursal_id', $sucursalId));
            })
            ->when($catIds !== null, fn ($q) => $q->whereIn('producto_id', $catIds))
            ->selectRaw('producto_id, SUM(cantidad) as total_vendido, SUM(subtotal) as total_ingreso, SUM(COALESCE(costo_unitario, 0) * cantidad) as total_costo')
            ->groupBy('producto_id')
            ->get();

        $grupoDe = Producto::withTrashed()->whereIn('id', $items->pluck('producto_id')->filter())->pluck($columna, 'id');
        [$modelo, $sin] = match ($columna) {
            'marca_id'     => [\App\Models\Marca::class, 'Sin marca'],
            'proveedor_id' => [\App\Models\Proveedor::class, 'Sin proveedor'],
            default        => [\App\Models\Categoria::class, 'Sin categoría'],
        };
        $nombres = $modelo::query()->whereIn('id', $grupoDe->filter()->unique())->pluck('nombre', 'id');

        $grupos = $items
            ->groupBy(function ($i) use ($grupoDe, $nombres) {
                $id = $i->producto_id ? ($grupoDe[$i->producto_id] ?? null) : null;

                return $id && isset($nombres[$id]) ? $id : 0;
            })
            ->map(function ($grupo, $id) use ($columna, $nombres, $sin) {
                $ingreso  = round((float) $grupo->sum('total_ingreso'), 2);
                $ganancia = round($ingreso - (float) $grupo->sum('total_costo'), 2);

                return [
                    $columna   => $id ?: null,
                    'nombre'   => $id ? $nombres[$id] : $sin,
                    'vendidos' => (int) $grupo->sum('total_vendido'),
                    'ingreso'  => $ingreso,
                    'ganancia' => $ganancia,
                    'margen'   => $ingreso > 0 ? round($ganancia * 100 / $ingreso, 1) : 0,
                ];
            })
            ->sortByDesc('ingreso')
            ->values();

        return response()->json($grupos);
    }

    /** Por el proveedor PRINCIPAL del producto, igual que Cortes: contar todos duplicaría la venta. */
    public function proveedoresReporte(Request $request)
    {
        return $this->agrupadoPorCatalogo($request, 'proveedor_id');
    }

    /** Ventas vigentes del periodo, sucursal y empleado pedidos. Incluye devoluciones (en negativo). */
    private function ventasDelPeriodo(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
        ]);
        $inicio     = $request->filled('fecha_inicio') ? Fechas::inicioDia($request->fecha_inicio) : Fechas::inicioMes();
        $fin        = $request->filled('fecha_fin')    ? Fechas::finDia($request->fecha_fin)      : Fechas::finDia();
        $sucursalId = $this->sucursalId($request);
        $empleado   = $this->empleadoId($request);

        return Venta::where('ventas.estado', '!=', 'cancelada')
            ->whereBetween('ventas.created_at', [$inicio, $fin])
            ->when($empleado, fn ($q) => $q->where('ventas.user_id', $empleado))
            ->when($sucursalId, fn ($q) => $q->where('ventas.sucursal_id', $sucursalId));
    }

    /**
     * Horas y días de la semana más fuertes. No resta devoluciones: ocurren a otra hora que la venta.
     * Las ventas capturadas después cuentan en su día, pero no en la hora (no se conoce).
     * `veces` = cuántos lunes, martes… hubo en el periodo, para comparar por promedio: en 30 días
     * hay días que caen 5 veces y otros 4. No cuenta días futuros ni anteriores a la primera venta.
     */
    public function horasReporte(Request $request)
    {
        $tz = Fechas::tz();
        // Agrupado por hora UTC en la base (máximo 24 filas por día) y convertido aquí a la hora del negocio.
        $filas = $this->ventasDelPeriodo($request)->whereNull('devolucion_de_id')
            ->selectRaw('SUBSTR(created_at, 1, 13) as h, CASE WHEN capturada_at IS NULL THEN 0 ELSE 1 END as sin_hora, COUNT(*) as ventas, SUM(total) as monto')
            ->groupByRaw('SUBSTR(created_at, 1, 13), CASE WHEN capturada_at IS NULL THEN 0 ELSE 1 END')
            ->toBase()->get();

        $dias     = array_fill(1, 7, ['ventas' => 0, 'monto' => 0.0]);
        $celdas   = [];
        $sinHora  = 0;
        foreach ($filas as $f) {
            $local = Carbon::createFromFormat('Y-m-d H', $f->h, 'UTC')->setTimezone($tz);
            $dia   = $local->dayOfWeekIso;
            $dias[$dia]['ventas'] += (int) $f->ventas;
            $dias[$dia]['monto']  += (float) $f->monto;
            if ($f->sin_hora) {
                $sinHora += (int) $f->ventas;
                continue;
            }
            $k = $dia.'-'.$local->hour;
            $celdas[$k] ??= ['dia' => $dia, 'hora' => $local->hour, 'ventas' => 0, 'monto' => 0.0];
            $celdas[$k]['ventas'] += (int) $f->ventas;
            $celdas[$k]['monto']  += (float) $f->monto;
        }

        $sucursalId = $this->sucursalId($request);
        $primera    = Venta::when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))->toBase()->min('created_at');
        $veces      = array_fill(1, 7, 0);
        if ($primera) {
            $desde = max($request->input('fecha_inicio') ?: now($tz)->startOfMonth()->toDateString(), Carbon::parse($primera, 'UTC')->setTimezone($tz)->toDateString());
            $hasta = min($request->input('fecha_fin') ?: Fechas::hoy(), Fechas::hoy());
            $total = $desde <= $hasta ? (int) Carbon::parse($desde)->diffInDays(Carbon::parse($hasta)) + 1 : 0;
            $iso   = Carbon::parse($desde)->dayOfWeekIso;
            for ($i = 0; $i < 7; $i++) {
                $veces[($iso - 1 + $i) % 7 + 1] = intdiv($total, 7) + ($i < $total % 7 ? 1 : 0);
            }
        }

        return response()->json([
            'dias' => collect($dias)->map(fn ($d, $n) => [
                'dia'      => $n,
                'ventas'   => $d['ventas'],
                'monto'    => round($d['monto'], 2),
                'veces'    => $veces[$n],
                'promedio' => $veces[$n] > 0 ? round($d['monto'] / $veces[$n], 2) : 0,
            ])->values(),
            'horas'    => collect($celdas)->map(fn ($c) => ['monto' => round($c['monto'], 2)] + $c)->sortBy([['hora', 'asc'], ['dia', 'asc']])->values(),
            'sin_hora' => $sinHora,
        ]);
    }

    /** Lo que vendió cada empleado. Una devolución se le resta a quien la registró, igual que en el filtro por empleado. */
    public function porEmpleado(Request $request)
    {
        $ventas = $this->ventasDelPeriodo($request)
            ->selectRaw('user_id, COUNT(CASE WHEN devolucion_de_id IS NULL THEN 1 END) as ventas, SUM(total) as total')
            ->groupBy('user_id')->toBase()->get();
        $partidas = $this->ventasDelPeriodo($request)
            ->join('venta_items', 'venta_items.venta_id', '=', 'ventas.id')
            ->selectRaw('ventas.user_id, SUM(venta_items.cantidad) as piezas, SUM(COALESCE(venta_items.costo_unitario, 0) * venta_items.cantidad) as costo')
            ->groupBy('ventas.user_id')->toBase()->get()->keyBy('user_id');
        $nombres = \App\Models\User::whereIn('id', $ventas->pluck('user_id')->filter())->pluck('name', 'id');

        return response()->json(['data' => $ventas->map(function ($v) use ($partidas, $nombres) {
            $total    = round((float) $v->total, 2);
            $ganancia = round($total - (float) ($partidas[$v->user_id]->costo ?? 0), 2);

            return [
                'id'       => $v->user_id,
                'nombre'   => $nombres[$v->user_id] ?? 'Usuario eliminado',
                'ventas'   => (int) $v->ventas,
                'piezas'   => (int) ($partidas[$v->user_id]->piezas ?? 0),
                'total'    => $total,
                'ticket'   => $v->ventas > 0 ? round($total / $v->ventas, 2) : 0,
                'ganancia' => $ganancia,
            ];
        })->sortByDesc('total')->values()]);
    }

    /**
     * Gastos registrados en las cajas durante el periodo, por motivo. Los pagos a proveedores no van
     * aquí: el costo de la mercancía ya se resta en la ganancia y contarlos sería restarla dos veces.
     * Los de una caja `solo_admin` solo los ve el admin; a los demás se les avisa que faltan.
     */
    public function gastosReporte(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
        ]);
        $inicio     = $request->filled('fecha_inicio') ? Fechas::inicioDia($request->fecha_inicio) : Fechas::inicioMes();
        $fin        = $request->filled('fecha_fin')    ? Fechas::finDia($request->fecha_fin)      : Fechas::finDia();
        $sucursalId = $this->sucursalId($request);

        $gastos = \App\Models\MovimientoCaja::with('origenFondo:id,solo_admin')
            ->where('tipo', 'gasto')->whereNull('cancelado_at')
            ->whereBetween('created_at', [$inicio, $fin])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get(['id', 'origen_fondo_id', 'monto', 'motivo']);

        $ocultos = false;
        if (! $request->user()?->hasRole('admin')) {
            [$reservados, $gastos] = $gastos->partition(fn ($g) => (bool) $g->origenFondo?->solo_admin);
            $ocultos = $reservados->isNotEmpty();
        }

        return response()->json([
            'total'      => round((float) $gastos->sum('monto'), 2),
            'cantidad'   => $gastos->count(),
            'ocultos'    => $ocultos,
            'por_motivo' => $gastos->groupBy(fn ($g) => mb_strtolower(trim((string) $g->motivo)))
                ->map(fn ($g) => [
                    'motivo'   => trim((string) $g->first()->motivo) ?: 'Sin motivo',
                    'cantidad' => $g->count(),
                    'monto'    => round((float) $g->sum('monto'), 2),
                ])->sortByDesc('monto')->values(),
        ]);
    }

    /**
     * Quién compra más en el periodo: compras (sin contar devoluciones), total (ya con las
     * devoluciones restadas) y la última compra de siempre, no solo la del periodo.
     */
    public function clientesReporte(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
        ]);

        $inicio     = $request->filled('fecha_inicio') ? Fechas::inicioDia($request->fecha_inicio) : Fechas::inicioMes();
        $fin        = $request->filled('fecha_fin')    ? Fechas::finDia($request->fecha_fin)      : Fechas::finDia();
        $sucursalId = $this->sucursalId($request);
        $empleado   = $this->empleadoId($request);

        $filas = Venta::where('estado', '!=', 'cancelada')
            ->whereBetween('created_at', [$inicio, $fin])
            ->when($empleado, fn ($q) => $q->where('user_id', $empleado))
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->selectRaw('cliente_id, COUNT(CASE WHEN devolucion_de_id IS NULL THEN 1 END) as compras, SUM(total) as total')
            ->groupBy('cliente_id')->toBase()->get();

        $sinCliente = $filas->first(fn ($f) => $f->cliente_id === null);
        $conCliente = $filas->filter(fn ($f) => $f->cliente_id !== null)->sortByDesc(fn ($f) => (float) $f->total);
        $top        = $conCliente->take(50);
        $ids        = $top->pluck('cliente_id');
        $nombres    = Cliente::withTrashed()->whereIn('id', $ids)->pluck('nombre', 'id');
        $ultimas    = Venta::where('estado', '!=', 'cancelada')->whereNull('devolucion_de_id')->whereIn('cliente_id', $ids)
            ->selectRaw('cliente_id, MAX(created_at) as ultima')->groupBy('cliente_id')->toBase()->pluck('ultima', 'cliente_id');

        return response()->json([
            'clientes' => $top->map(fn ($f) => [
                'id'            => (int) $f->cliente_id,
                'nombre'        => $nombres[$f->cliente_id] ?? 'Cliente eliminado',
                'compras'       => (int) $f->compras,
                'total'         => round((float) $f->total, 2),
                'promedio'      => $f->compras > 0 ? round((float) $f->total / $f->compras, 2) : 0,
                'ultima_compra' => isset($ultimas[$f->cliente_id])
                    ? Carbon::parse($ultimas[$f->cliente_id], 'UTC')->setTimezone(Fechas::tz())->format('Y-m-d') : null,
            ])->values(),
            'num_clientes' => $conCliente->count(),
            'sin_cliente'  => ['compras' => (int) ($sinCliente->compras ?? 0), 'total' => round((float) ($sinCliente->total ?? 0), 2)],
        ]);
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
