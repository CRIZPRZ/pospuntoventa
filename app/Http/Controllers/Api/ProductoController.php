<?php

namespace App\Http\Controllers\Api;

use App\Models\CampoProducto;
use App\Models\Categoria;
use App\Models\Marca;
use App\Models\ImportacionProducto;
use App\Models\Producto;
use App\Services\ImportacionProductosService;
use App\Services\InventarioService;
use App\Services\KitService;
use App\Services\MercadoLibreService;
use App\Support\Fechas;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class ProductoController extends Controller
{
    use ScopesBySucursal;

    // Relaciones que siempre acompañan a un producto en las respuestas.
    public const RELACIONES = ['categoria', 'marca', 'proveedor', 'proveedores:id,nombre', 'mercadoLibre'];

    private const PARTE_CATALOGO = 1000;

    public function __construct(private MercadoLibreService $meliService)
    {
    }

    public function index(Request $request)
    {
        $query = $this->applySucursalScope(
            // `id` desempata: los importados comparten created_at y sin él se repetían o faltaban entre páginas.
            Producto::with(self::RELACIONES)->latest()->orderByDesc('id')
        );

        if ($request->filled('q')) {
            $search = $request->string('q');
            $query->where(function ($q) use ($search) {
                $q->where('nombre', 'like', "%{$search}%")
                    ->orWhere('codigo', 'like', "%{$search}%")
                    ->orWhere('codigo_barras', 'like', "%{$search}%")
                    ->orWhereHas('categoria', fn ($categoria) => $categoria->where('nombre', 'like', "%{$search}%"))
                    ->orWhereHas('marca', fn ($marca) => $marca->where('nombre', 'like', "%{$search}%"))
                    // Campos personalizados (JSON): busca en el texto de los valores.
                    // (CAST + LOWER: en MySQL el JSON compara distinguiendo mayúsculas).
                    ->orWhereRaw('LOWER(CAST(atributos AS CHAR)) LIKE ?', ['%'.mb_strtolower((string) $search).'%']);
            });
        }

        if ($request->filled('categoria')) {
            $query->whereHas('categoria', fn ($q) => $q->where('nombre', $request->categoria));
        }

        if ($request->filled('categoria_id')) {
            $query->where('categoria_id', $request->integer('categoria_id'));
        }

        if ($request->filled('marca')) {
            $query->whereHas('marca', fn ($q) => $q->where('nombre', $request->marca));
        }

        if ($request->filled('marca_id')) {
            $query->where('marca_id', $request->integer('marca_id'));
        }

        if ($request->filled('proveedor_id')) {
            // Cualquiera de sus proveedores, no solo el principal.
            $query->whereHas('proveedores', fn ($q) => $q->where('proveedores.id', $request->integer('proveedor_id')));
        }

        // Pantallas que mueven existencias piden `kits=sin`: un kit no se surte ni se ajusta.
        match ($request->input('kits')) {
            'sin'   => $query->where('es_kit', false),
            'solo'  => $query->where('es_kit', true),
            default => null,
        };

        // Etiqueta de báscula: el POS manda el número de producto que trae el código (sin ceros a la izquierda).
        if ($request->filled('bascula')) {
            $plu = ltrim((string) $request->input('bascula'), '0');
            $query->whereIn('unidad', array_keys(\App\Support\Cantidad::GRANEL))
                ->whereIn('codigo_barras', array_map(fn ($n) => str_pad($plu, $n, '0', STR_PAD_LEFT), range(max(1, strlen($plu)), 6)));
        }

        // Filtros de estado: van aquí y no en el frontend, que solo tiene la página actual.
        match ($request->input('stock')) {
            'bajo'      => $query->stockBajo(InventarioService::stockMinimoGeneral()),
            'sin_stock' => $query->where('es_kit', false)->where('stock', '<=', 0),
            default     => null,
        };

        match ($request->input('mercado_libre')) {
            'published'     => $query->whereHas('mercadoLibre'),
            'not_published' => $query->whereDoesntHave('mercadoLibre'),
            default         => null,
        };

        // Campo personalizado: campo_id + campo_valor (exacto en número/lista, contiene en texto).
        if ($request->filled('campo_id') && $request->filled('campo_valor')) {
            $campo = CampoProducto::find($request->integer('campo_id'));
            if ($campo) {
                $ruta = 'atributos->'.$campo->id;
                $valor = (string) $request->input('campo_valor');
                match ($campo->tipo) {
                    'numero' => is_numeric($valor) ? $query->where($ruta, (float) $valor) : $query->whereRaw('1 = 0'),
                    'lista'  => $query->where($ruta, $valor),
                    default  => $query->whereRaw('LOWER('.$query->getQuery()->getGrammar()->wrap($ruta).') LIKE ?', ['%'.mb_strtolower($valor).'%']),
                };
            }
        }

        if ($request->has('activo')) {
            $query->where('activo', filter_var($request->activo, FILTER_VALIDATE_BOOLEAN));
        }

        // Orden: precio (mayor/menor) o nombre; por default los más recientes. `id` siempre desempata
        // para que la paginación no repita ni salte productos con el mismo valor.
        $orden = match ($request->input('orden')) {
            'precio_desc' => ['precio', 'desc'],
            'precio_asc'  => ['precio', 'asc'],
            'nombre'      => ['nombre', 'asc'],
            default       => null,
        };
        if ($orden) {
            $query->reorder()->orderBy($orden[0], $orden[1])->orderByDesc('id');
        }

        // El mínimo de mayoreo va calculado: el cajero no puede leer la configuración del negocio.
        $general = InventarioService::mayoreoGeneral();

        $pagina = $query->paginate($request->integer('per_page', 50));
        KitService::enriquecer($pagina->getCollection());

        return response()->json($pagina->through(fn (Producto $p) => $p->setAttribute('mayoreo_minimo', $p->mayoreoMinimo($general))));
    }

    /**
     * Lo mínimo de cada producto para vender: el POS lo guarda en el equipo y al escanear no espera al servidor.
     * `desde` = solo lo que cambió desde la `hora` de la respuesta anterior; `despues` = siguiente parte (id).
     */
    public function catalogoPos(Request $request)
    {
        $data = $request->validate(['desde' => ['nullable', 'integer', 'min:0'], 'despues' => ['nullable', 'integer', 'min:0']]);
        $hora = now()->timestamp;
        $general = InventarioService::mayoreoGeneral();

        $query = $this->applySucursalScope(Producto::query())->select([
            'id', 'nombre', 'codigo', 'codigo_barras', 'precio', 'precio_mayoreo', 'mayoreo_desde', 'stock', 'stock_minimo',
            'unidad', 'categoria_id', 'marca_id', 'imagen', 'imagenes', 'control_stock', 'es_kit', 'activo', 'deleted_at',
        ])->where('id', '>', $data['despues'] ?? 0)->orderBy('id')->limit(self::PARTE_CATALOGO);

        if (isset($data['desde'])) {
            // 30 s de margen: un cambio puede terminar de guardarse después de la hora con que se marcó.
            // Los kits van siempre: sus existencias salen de sus piezas y no cambian su fecha.
            $desde = \Illuminate\Support\Carbon::createFromTimestamp($data['desde'] - 30, config('app.timezone'));
            $query->withTrashed()->where(fn ($q) => $q->where('updated_at', '>=', $desde)
                ->orWhere(fn ($k) => $k->where('es_kit', true)->where('activo', true)->whereNull('deleted_at')));
        } else {
            $query->where('activo', true);
        }

        $productos = $query->get();
        $ultimo = $productos->count() === self::PARTE_CATALOGO ? $productos->last()->id : null;
        [$vigentes, $quitar] = $productos->partition(fn (Producto $p) => $p->activo && ! $p->trashed());
        KitService::enriquecer($vigentes);

        return response()->json([
            'productos' => $vigentes->map(fn (Producto $p) => $p->setAttribute('mayoreo_minimo', $p->mayoreoMinimo($general))->makeHidden(['activo', 'deleted_at', 'precio_compra']))->values(),
            'quitar'    => $quitar->pluck('id')->values(),
            'siguiente' => $ultimo,
            'hora'      => $hora,
            'mayoreo'   => $general, // si cambia el general, el POS vuelve a pedir todo
        ]);
    }

    /**
     * Ids para los botones del POS: lo que más veces se vendió en 30 días. Cuenta ventas, no piezas.
     * Lo que no se puede escanear (sin código, o a granel) pesa el triple: ahí es donde un botón ahorra tiempo.
     */
    public function masVendidos()
    {
        $ids = DB::table('ventas as v')->join('venta_items as i', 'i.venta_id', '=', 'v.id')->join('productos as p', 'p.id', '=', 'i.producto_id')
            ->where('v.empresa_id', app('tenant_id'))
            ->when($this->sucursalId(), fn ($q, $id) => $q->where('v.sucursal_id', $id)->where('p.sucursal_id', $id))
            ->where('v.estado', '!=', 'cancelada')->whereNull('v.devolucion_de_id')
            ->where('v.created_at', '>=', Fechas::haceDias(30))
            ->where('p.activo', true)->whereNull('p.deleted_at')
            ->groupBy('p.id', 'p.codigo_barras', 'p.unidad')
            ->orderByRaw("COUNT(*) * CASE WHEN COALESCE(p.codigo_barras, '') = '' OR p.unidad IN ('kg', 'litro', 'metro') THEN 3 ELSE 1 END DESC")
            ->orderByDesc('p.id')->limit(24)->pluck('p.id');

        return response()->json(['ids' => $ids]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['sucursal_id'] = $this->sucursalId();
        $proveedores = self::extraerProveedores($data);
        $producto = DB::transaction(function () use ($data, $proveedores) {
            $producto = Producto::create($data);
            if ($proveedores !== null) {
                $producto->guardarProveedores($producto->proveedor_id, $proveedores);
            }
            return $producto;
        })->load(self::RELACIONES);

        return response()->json($producto, 201);
    }

    public function show(Producto $producto)
    {
        $producto->load(self::RELACIONES);
        KitService::enriquecer($producto);

        return response()->json($producto);
    }

    public function update(Request $request, Producto $producto)
    {
        abort_if((bool) $producto->es_kit, 422, 'Es un kit: actualiza EventPOS para poder editarlo.');
        $data = $this->validated($request, $producto);
        $proveedores = self::extraerProveedores($data);
        $motivo = $request->validate(['motivo_stock' => ['nullable', 'string', 'max:255']])['motivo_stock'] ?? null;
        if (array_key_exists('stock', $data) && \App\Support\Cantidad::num($data['stock']) !== $producto->stock && blank($motivo)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'motivo_stock' => "La existencia cambiaría de {$producto->stock} a {$data['stock']}. Escribe el motivo del cambio (ej. conteo físico, merma).",
            ]);
        }
        InventarioService::con(
            ['tipo' => 'ajuste', 'referencia' => 'Edición de producto', 'nota' => $motivo],
            fn () => DB::transaction(function () use ($producto, $data, $proveedores) {
                // Cliente que solo conoce `proveedor_id` (app de escritorio anterior): cambiarlo reemplaza
                // al único que tenía; si hay varios, los demás se conservan.
                if ($proveedores === null && array_key_exists('proveedor_id', $data) && (int) $data['proveedor_id'] !== (int) $producto->proveedor_id) {
                    $actuales = $producto->proveedores()->pluck('producto_proveedor.ultimo_costo', 'proveedores.id')->all();
                    if (count($actuales) <= 1 || !$data['proveedor_id']) {
                        unset($actuales[$producto->proveedor_id]);
                    }
                    $proveedores = ($data['proveedor_id'] ? [(int) $data['proveedor_id'] => $actuales[$data['proveedor_id']] ?? null] : []) + $actuales;
                }
                $producto->update($data);
                if ($proveedores !== null) {
                    $producto->guardarProveedores($producto->proveedor_id, $proveedores);
                }
            })
        );
        $producto = $producto->fresh(self::RELACIONES);

        if ($producto->mercadoLibre->isNotEmpty()) {
            try {
                $this->meliService->syncProductData($producto);
            } catch (\Throwable $e) {
                Log::warning('No se pudo sincronizar el producto con Mercado Libre al editarlo', [
                    'producto_id' => $producto->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return response()->json($producto->fresh(self::RELACIONES));
    }

    /**
     * POST /api/productos/{producto}/agregar-stock  {cantidad}
     * Suma existencias (no reemplaza). Lo usa el POS cuando un producto se quedó
     * sin stock al momento de vender. Incremento atómico con lock para que dos
     * cajas sumando al mismo tiempo no se pisen.
     */
    public function agregarStock(Request $request, Producto $producto)
    {
        abort_unless($request->user()->canAny(['registrar entradas', 'gestionar productos']), 403, 'No tienes permiso para agregar existencias.');

        $data = $request->validate([
            'cantidad' => ['required', 'numeric', 'gt:0', 'max:100000'],
        ]);
        $data['cantidad'] = \App\Support\Cantidad::exigir($producto, $data['cantidad']);

        $producto = \Illuminate\Support\Facades\DB::transaction(function () use ($producto, $data) {
            $locked = Producto::lockForUpdate()->findOrFail($producto->id);
            $locked->rechazarSiEsKit();
            InventarioService::con(
                ['tipo' => 'entrada', 'referencia' => 'Punto de venta', 'nota' => 'Agregado al vender sin existencias'],
                fn () => $locked->increment('stock', $data['cantidad'])
            );
            return $locked->fresh(self::RELACIONES);
        });

        if ($producto->mercadoLibre->isNotEmpty()) {
            try {
                $this->meliService->syncProductData($producto);
            } catch (\Throwable $e) {
                Log::warning('No se pudo sincronizar el stock con Mercado Libre al agregar existencias', [
                    'producto_id' => $producto->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return response()->json($producto->setAttribute('mayoreo_minimo', $producto->mayoreoMinimo(InventarioService::mayoreoGeneral())));
    }

    public function destroy(Producto $producto)
    {
        $kit = $producto->enKits()->value('productos.nombre');
        abort_if($kit !== null, 422, "No se puede eliminar: está en el kit {$kit}. Quítalo de ahí primero.");
        $producto->delete();

        return response()->json(['message' => 'Producto eliminado']);
    }

    public function buscar(Request $request)
    {
        $request->validate(['q' => ['nullable', 'string', 'max:255']]);

        return $this->index($request);
    }

    /** Vista previa de la importación: mismos renglones que `importar`, sin guardar nada. */
    public function importarPrevia(Request $request)
    {
        $data = $request->validate(['productos' => ['required', 'array', 'min:1', 'max:5000']]);

        return response()->json((new ImportacionProductosService($this->sucursalId()))->previa($data['productos']));
    }

    /**
     * { productos: [...], archivo?, importacion_id? }. Los archivos grandes llegan en partes: la primera respuesta
     * trae `importacion_id` y las siguientes lo mandan para quedar en la misma importación (y revertirse juntas).
     */
    public function importar(Request $request)
    {
        $data = $request->validate([
            'productos'      => ['required', 'array', 'min:1', 'max:5000'],
            'archivo'        => ['nullable', 'string', 'max:255'],
            'importacion_id' => ['nullable', 'integer'],
        ]);

        $importacion = empty($data['importacion_id'])
            ? ImportacionProducto::create(['sucursal_id' => $this->sucursalId(), 'user_id' => $request->user()?->id, 'archivo' => $data['archivo'] ?? null])
            : $this->applySucursalScope(ImportacionProducto::whereNull('revertida_at'))->findOrFail($data['importacion_id']);

        return response()->json((new ImportacionProductosService($this->sucursalId()))->importar($importacion, $data['productos']));
    }

    public function importaciones()
    {
        return response()->json($this->applySucursalScope(
            ImportacionProducto::with('user:id,name')->where(fn ($q) => $q->where('creados', '>', 0)->orWhere('actualizados', '>', 0))
        )->latest('id')->limit(30)->get());
    }

    /** Qué pasaría al revertir; no cambia nada. */
    public function importacionPlan(int $importacion)
    {
        $imp = $this->applySucursalScope(ImportacionProducto::query())->findOrFail($importacion);
        abort_if($imp->revertida_at !== null, 422, 'Esta importación ya se revirtió.');

        return response()->json(ImportacionProductosService::resumen((new ImportacionProductosService($this->sucursalId()))->plan($imp)));
    }

    public function revertirImportacion(Request $request, int $importacion)
    {
        $imp = $this->applySucursalScope(ImportacionProducto::query())->findOrFail($importacion);
        set_time_limit(300);

        return response()->json((new ImportacionProductosService($imp->sucursal_id))->revertir($imp, $request->user()?->id));
    }

    /**
     * Saca `proveedores` de los datos validados como [id => último costo]; null si no vino.
     * El principal (`proveedor_id`) siempre forma parte de la lista.
     */
    private static function extraerProveedores(array &$data): ?array
    {
        $lista = $data['proveedores'] ?? null;
        unset($data['proveedores']);
        if ($lista === null) {
            return null;
        }
        $costos = [];
        foreach ($lista as $p) {
            $costos[(int) $p['id']] = isset($p['costo']) ? round((float) $p['costo'], 2) : null;
        }
        if (!empty($data['proveedor_id'])) {
            $costos += [(int) $data['proveedor_id'] => null];
        }
        return $costos;
    }

    private function validated(Request $request, ?Producto $producto = null): array
    {
        if (is_string($request->input('proveedores'))) {
            // FormData (producto con fotos) lo manda como JSON.
            $request->merge(['proveedores' => json_decode($request->input('proveedores'), true)]);
        }
        $delNegocio = fn () => Rule::exists('proveedores', 'id')->where('empresa_id', app()->bound('tenant_id') ? app('tenant_id') : 0);

        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:255'],
            'descripcion' => ['nullable', 'string'],
            'codigo' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('productos', 'codigo')->ignore($producto),
            ],
            'codigo_barras' => ['nullable', 'string', 'max:255'],
            'categoria_id' => ['nullable', 'exists:categorias,id'],
            'categoria' => ['nullable', 'string', 'max:255'],
            'marca_id' => ['nullable', 'integer', Rule::exists('marcas', 'id')->where('empresa_id', app()->bound('tenant_id') ? app('tenant_id') : 0)],
            'marca' => ['nullable', 'string', 'max:255'],
            'proveedor_id' => ['nullable', 'integer', $delNegocio()],
            'proveedores' => ['nullable', 'array', 'max:20'],
            'proveedores.*.id' => ['required', 'integer', 'distinct', $delNegocio()],
            'proveedores.*.costo' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'precio' => ['required', 'numeric', 'min:0'],
            'precio_mayoreo' => ['nullable', 'numeric', 'min:0'],
            'mayoreo_desde' => ['nullable', 'integer', 'min:0', 'max:9999', 'not_in:1'],
            'precio_compra' => ['nullable', 'numeric', 'min:0'],
            // Al editar solo hace falta si cambia: así no se pisa lo que se vendió con el formulario abierto.
            'stock' => [$producto ? 'sometimes' : 'required', 'required', 'numeric', 'min:0', 'max:999999999'],
            'stock_minimo' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            // pieza, o a granel: kg, litro, metro (acepta fracciones).
            'unidad' => ['sometimes', Rule::in(['pieza', ...array_keys(\App\Support\Cantidad::GRANEL)])],
            'imagen' => ['nullable', 'string', 'max:255'],
            'imagenes' => ['nullable', 'array', 'max:8'],
            'imagenes.*' => ['image', 'max:4096', 'dimensions:min_width=500,min_height=500'],
            'imagenes_mantener' => ['nullable', 'array'],
            'imagenes_mantener.*' => ['nullable', 'string'],
            'activo' => ['nullable', 'boolean'],
            'disponible_ml' => ['nullable', 'boolean'],
            'control_stock' => ['nullable', 'boolean'],
            'puntos_por_unidad' => ['nullable', 'integer', 'min:0'],
            'atributos' => ['nullable'],
        ]);

        if (array_key_exists('atributos', $data)) {
            $data['atributos'] = self::normalizarAtributos($data['atributos'], $producto?->atributos ?? [], true);
        }

        if ($request->hasFile('imagenes') || $request->has('imagenes_mantener')) {
            // Base: images to keep (if imagenes_mantener sent, use that; otherwise keep all existing)
            $base = $request->has('imagenes_mantener')
                ? collect($request->input('imagenes_mantener', []))->filter()->values()->all()
                : collect($producto?->imagenes ?? [])->filter()->values()->all();

            // Append new uploaded files
            if ($request->hasFile('imagenes')) {
                foreach ($request->file('imagenes') as $imagen) {
                    $base[] = $imagen->store('productos', 'public');
                }
            }

            $data['imagenes'] = array_values(array_slice($base, 0, 8));
            $data['imagen'] = $data['imagenes'][0] ?? $data['imagen'] ?? null;
        }

        unset($data['imagenes_mantener']);

        if (! empty($data['categoria']) && empty($data['categoria_id'])) {
            $categoria = Categoria::firstOrCreate(
                ['nombre' => $data['categoria'], 'sucursal_id' => $this->sucursalId()],
                ['descripcion' => null, 'color' => '#2563eb', 'activo' => true]
            );
            $data['categoria_id'] = $categoria->id;
        }

        unset($data['categoria']);

        // Igual que categoría: se puede mandar el nombre y se crea si no existe.
        if (! empty($data['marca']) && empty($data['marca_id'])) {
            $data['marca_id'] = Marca::firstOrCreate(
                ['nombre' => trim($data['marca']), 'sucursal_id' => $this->sucursalId()],
                ['descripcion' => null, 'color' => '#6366f1', 'activo' => true]
            )->id;
        }
        unset($data['marca']);

        return $data;
    }

    /**
     * Valores de campos personalizados: {id de campo: valor}. Solo campos del negocio; cada valor
     * se normaliza por tipo. `$reemplazar`: el formulario manda todos los campos (vacío = quitar);
     * la importación solo agrega/actualiza los que trae.
     */
    public static function normalizarAtributos(mixed $entrada, array $actuales, bool $reemplazar): ?array
    {
        if (is_string($entrada)) {
            $entrada = json_decode($entrada, true); // FormData (producto con fotos) lo manda como JSON
        }
        if (!is_array($entrada)) {
            return $reemplazar ? null : ($actuales ?: null);
        }

        $campos = CampoProducto::query()->whereIn('id', array_keys($entrada))->get()->keyBy('id');
        $resultado = $actuales;
        foreach ($entrada as $id => $valor) {
            $campo = $campos->get((int) $id);
            if (!$campo) {
                continue;
            }
            $limpio = $campo->normalizar($valor);
            if ($limpio === null) {
                unset($resultado[$campo->id]);
            } else {
                $resultado[$campo->id] = $limpio;
            }
        }

        return $resultado ?: null;
    }

    public function imprimirEtiqueta(Request $request, Producto $producto)
    {
        $request->validate([
            'cantidad' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $cantidad = (int) ($request->input('cantidad', 1));
        $impresion = (new ConfiguracionController())->mergedConfig()['impresion'] ?? [];

        $barcode = $producto->codigo_barras ?: 'PROD-' . str_pad($producto->id, 6, '0', STR_PAD_LEFT);
        $precio = number_format($producto->precio ?? 0, 2);

        try {
            $connector = \App\Support\ConectorImpresora::abrir($impresion);
            $printer = new \Mike42\Escpos\Printer($connector);

            for ($i = 0; $i < $cantidad; $i++) {
                $printer->setJustification(\Mike42\Escpos\Printer::JUSTIFY_CENTER);
                $printer->setEmphasis(true);
                $printer->text(mb_substr($producto->nombre, 0, 24) . "\n");
                $printer->setEmphasis(false);

                $printer->setBarcodeHeight(60);
                $printer->setBarcodeTextPosition(\Mike42\Escpos\Printer::BARCODE_TEXT_BELOW);
                $printer->barcode($barcode, \Mike42\Escpos\Printer::BARCODE_CODE128);

                $printer->text("\n");
                $printer->setEmphasis(true);
                $printer->text('$' . $precio . "\n");
                $printer->setEmphasis(false);

                $printer->feed(2);
                $printer->cut();
            }

            $printer->close();

            return response()->json(['message' => 'Etiqueta impresa correctamente']);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al imprimir: ' . $e->getMessage()], 500);
        }
    }
}
