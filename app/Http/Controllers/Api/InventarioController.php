<?php

namespace App\Http\Controllers\Api;

use App\Support\Cantidad;
use App\Support\Fechas;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Models\EntradaMercancia;
use App\Models\InventarioMovimiento;
use App\Models\Producto;
use App\Models\ProductoCambio;
use App\Models\Proveedor;
use App\Services\InventarioService;
use App\Services\MercadoLibreService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Kardex (movimientos de inventario) y entradas de mercancía (surtido en lote).
 */
class InventarioController extends Controller
{
    use ScopesBySucursal;

    public function __construct(private InventarioService $inventario, private MercadoLibreService $meli)
    {
    }

    /**
     * GET /api/inventario/movimientos
     * Filtros: producto_id, categoria_id, marca_id, tipo, user_id, fecha_inicio, fecha_fin, q (nombre/código).
     */
    public function movimientos(Request $request)
    {
        $request->validate([
            'producto_id'  => 'nullable|integer',
            'categoria_id' => 'nullable|integer',
            'marca_id'     => 'nullable|integer',
            'tipo'         => ['nullable', Rule::in(InventarioMovimiento::TIPOS)],
            'user_id'      => 'nullable|integer',
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
            'q'            => 'nullable|string|max:100',
            'per_page'     => 'nullable|integer|min:1|max:200',
        ]);

        $sucursalId = $this->sucursalId();

        $query = InventarioMovimiento::with(['producto:id,nombre,codigo_barras,categoria_id,marca_id', 'user:id,name', 'cambios:id,movimiento_id,cambios'])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->when($request->filled('producto_id'), fn ($q) => $q->where('producto_id', $request->integer('producto_id')))
            ->when($request->filled('tipo'), fn ($q) => $q->where('tipo', $request->tipo))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('fecha_inicio'), fn ($q) => $q->where('created_at', '>=', Fechas::inicioDia($request->fecha_inicio)))
            ->when($request->filled('fecha_fin'), fn ($q) => $q->where('created_at', '<=', Fechas::finDia($request->fecha_fin)))
            ->when($request->filled('categoria_id'), fn ($q) => $q->whereIn('producto_id',
                Producto::withTrashed()->where('categoria_id', $request->integer('categoria_id'))->select('id')))
            ->when($request->filled('marca_id'), fn ($q) => $q->whereIn('producto_id',
                Producto::withTrashed()->where('marca_id', $request->integer('marca_id'))->select('id')))
            // q busca como en Eleventa: producto/código, usuario (cajero), categoría o marca
            // (departamento) del producto, o la referencia del movimiento (folio).
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = $request->string('q');
                $like = "%{$term}%";
                $q->where(function ($w) use ($like) {
                    $w->whereIn('producto_id', Producto::withTrashed()
                        ->where(fn ($p) => $p->where('nombre', 'like', $like)->orWhere('codigo_barras', 'like', $like)
                            ->orWhereHas('categoria', fn ($c) => $c->where('nombre', 'like', $like))
                            ->orWhereHas('marca', fn ($m) => $m->where('nombre', 'like', $like)))
                        ->select('id'))
                      ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like))
                      ->orWhere('referencia', 'like', $like);
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return response()->json($query->paginate($request->integer('per_page', 50)));
    }

    /**
     * POST /api/inventario/ajuste {producto_id, existencia, motivo}
     * Corrige la existencia a lo que se contó físicamente. Queda en el kardex como `ajuste`
     * con su motivo. Requiere 'gestionar productos' (igual que editar el stock del producto).
     */
    public function ajustar(Request $request)
    {
        abort_unless($request->user()->can('gestionar productos'), 403, 'No tienes permiso para ajustar existencias.');
        $data = $request->validate([
            'producto_id' => ['required', 'integer'],
            'existencia'  => ['required', 'numeric', 'min:0', 'max:9999999'],
            'motivo'      => ['required', 'string', 'max:255'],
        ], ['motivo.required' => 'Escribe el motivo del ajuste (ej. conteo físico, merma, producto dañado).']);

        $producto = \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
            $p = Producto::query()->lockForUpdate()->findOrFail($data['producto_id']);
            $p->rechazarSiEsKit();
            abort_if($this->sucursalId() && $p->sucursal_id && (int) $p->sucursal_id !== $this->sucursalId(), 404);
            $data['existencia'] = Cantidad::exigir($p, $data['existencia']);
            if ($p->stock === $data['existencia']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['existencia' => "La existencia ya es {$data['existencia']}."]);
            }
            InventarioService::con(
                ['tipo' => 'ajuste', 'referencia' => 'Ajuste de inventario', 'nota' => $data['motivo']],
                fn () => $p->update(['stock' => $data['existencia']])
            );

            return $p->fresh('mercadoLibre');
        });

        if ($producto->mercadoLibre->isNotEmpty()) {
            try {
                $this->meli->syncProductData($producto);
            } catch (\Throwable $e) {
                Log::warning('No se pudo sincronizar con Mercado Libre el ajuste de inventario', ['producto_id' => $producto->id, 'message' => $e->getMessage()]);
            }
        }

        return response()->json(['data' => $producto->only(['id', 'nombre', 'stock'])]);
    }

    /**
     * GET /api/inventario/productos/{producto}/kardex
     * Movimientos de un producto (más recientes primero) + resumen.
     */
    public function kardexProducto(Request $request, Producto $producto)
    {
        $request->validate([
            'tipo'         => ['nullable', Rule::in(InventarioMovimiento::TIPOS)],
            'fecha_inicio' => 'nullable|date',
            'fecha_fin'    => 'nullable|date|after_or_equal:fecha_inicio',
            'orden'        => 'nullable|in:asc,desc',
            'per_page'     => 'nullable|integer|min:1|max:200',
        ]);

        $query = InventarioMovimiento::where('producto_id', $producto->id)
            ->when($request->filled('tipo'), fn ($q) => $q->where('tipo', $request->tipo))
            ->when($request->filled('fecha_inicio'), fn ($q) => $q->where('created_at', '>=', Fechas::inicioDia($request->fecha_inicio)))
            ->when($request->filled('fecha_fin'), fn ($q) => $q->where('created_at', '<=', Fechas::finDia($request->fecha_fin)));

        // Un movimiento sin costo guardado se valúa con el precio de compra actual (la pantalla lo marca).
        $costo = (float) $producto->precio_compra;
        $resumen = (clone $query)->selectRaw(
            'SUM(CASE WHEN cantidad > 0 THEN cantidad ELSE 0 END) as entradas,
             SUM(CASE WHEN cantidad < 0 THEN -cantidad ELSE 0 END) as salidas,
             SUM(CASE WHEN cantidad > 0 THEN cantidad * COALESCE(costo_unitario, ?) ELSE 0 END) as entradas_costo,
             SUM(CASE WHEN cantidad < 0 THEN -cantidad * COALESCE(costo_unitario, ?) ELSE 0 END) as salidas_costo',
            [$costo, $costo]
        )->first();

        $orden = $request->input('orden', 'desc');
        $movs = $query->with(['user:id,name', 'cambios:id,movimiento_id,cambios'])
            ->orderBy('created_at', $orden)->orderBy('id', $orden)
            ->paginate($request->integer('per_page', 50));

        return response()->json([
            'producto' => $producto->only(['id', 'nombre', 'codigo_barras', 'unidad', 'stock', 'stock_minimo', 'precio_compra', 'precio']) + [
                'categoria' => $producto->categoria?->nombre,
                'marca'     => $producto->marca?->nombre,
                'minimo'    => $producto->stock_minimo ?: InventarioService::stockMinimoGeneral(),
                'es_kit'    => (bool) $producto->es_kit,
                'eliminado' => $producto->trashed(),
            ],
            'resumen'  => [
                'entradas'       => Cantidad::num($resumen->entradas ?? 0),
                'salidas'        => Cantidad::num($resumen->salidas ?? 0),
                'entradas_costo' => round((float) ($resumen->entradas_costo ?? 0), 2),
                'salidas_costo'  => round((float) ($resumen->salidas_costo ?? 0), 2),
                'stock'          => $producto->stock,
            ],
            'movimientos' => $movs,
        ]);
    }

    /** GET /api/inventario/productos/{producto}/cambios — quién cambió qué dato (también de productos eliminados). */
    public function cambiosProducto(Request $request, int $producto)
    {
        $producto = Producto::withTrashed()->findOrFail($producto);

        return response()->json(
            ProductoCambio::with('user:id,name')->where('producto_id', $producto->id)
                ->orderByDesc('created_at')->orderByDesc('id')
                ->paginate(min(100, $request->integer('per_page', 25)))
        );
    }

    /** GET /api/inventario/entradas */
    public function entradas(Request $request)
    {
        $sucursalId = $this->sucursalId();

        return response()->json(
            EntradaMercancia::with(['proveedor:id,nombre', 'user:id,name'])
                ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
                ->latest()->orderByDesc('id')
                ->paginate($request->integer('per_page', 20))
        );
    }

    /** GET /api/inventario/entradas/{entrada} */
    public function entrada(EntradaMercancia $entrada)
    {
        return response()->json($entrada->load([
            'proveedor:id,nombre', 'user:id,name',
            'movimientos' => fn ($q) => $q->orderBy('id'),
            'movimientos.producto:id,nombre,codigo_barras',
        ]));
    }

    /**
     * POST /api/inventario/entradas
     * Surtido en lote: { proveedor_id?, nota?, actualizar_costo?, items: [{producto_id, cantidad, costo_unitario?}] }
     */
    public function registrarEntrada(Request $request)
    {
        abort_unless($request->user()->canAny(['registrar entradas', 'gestionar productos']), 403, 'No tienes permiso para registrar entradas de mercancía.');

        $data = $request->validate([
            'proveedor_id'           => ['nullable', 'integer'],
            'nota'                   => ['nullable', 'string', 'max:500'],
            'actualizar_costo'       => ['nullable', 'boolean'],
            'items'                  => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.producto_id'    => ['required', 'integer'],
            'items.*.cantidad'       => ['required', 'numeric', 'gt:0', 'max:100000'],
            'items.*.costo_unitario' => ['nullable', 'numeric', 'min:0'],
        ], [
            'items.required' => 'Agrega al menos un producto con cantidad.',
            'items.min'      => 'Agrega al menos un producto con cantidad.',
        ]);

        // Los IDs se validan contra el tenant (el scope global de Producto/Proveedor).
        $ids = collect($data['items'])->pluck('producto_id')->unique();
        $existentes = Producto::whereIn('id', $ids)->pluck('id');
        if ($existentes->count() !== $ids->count()) {
            return response()->json(['message' => 'Uno o más productos no existen.'], 422);
        }
        if (!empty($data['proveedor_id']) && !Proveedor::whereKey($data['proveedor_id'])->exists()) {
            return response()->json(['message' => 'El proveedor no existe.'], 422);
        }

        $entrada = $this->inventario->registrarEntrada(
            $data['items'],
            $data['proveedor_id'] ?? null,
            $data['nota'] ?? null,
            (bool) ($data['actualizar_costo'] ?? false),
            $request->user()->id,
        );

        $this->meli->syncExistencias($ids->all()); // fuera de la transacción

        return response()->json($entrada, 201);
    }
}
