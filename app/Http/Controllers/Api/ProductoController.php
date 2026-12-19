<?php

namespace App\Http\Controllers\Api;

use App\Models\CampoProducto;
use App\Models\Categoria;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Services\InventarioService;
use App\Services\MercadoLibreService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class ProductoController extends Controller
{
    use ScopesBySucursal;

    // Relaciones que siempre acompañan a un producto en las respuestas.
    private const RELACIONES = ['categoria', 'marca', 'proveedor', 'mercadoLibre'];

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
            $query->where('proveedor_id', $request->integer('proveedor_id'));
        }

        // Filtros de estado: van aquí y no en el frontend, que solo tiene la página actual.
        match ($request->input('stock')) {
            'bajo'      => $query->stockBajo(InventarioService::stockMinimoGeneral()),
            'sin_stock' => $query->where('stock', '<=', 0),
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

        return response()->json($query->paginate($request->integer('per_page', 50)));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['sucursal_id'] = $this->sucursalId();
        $producto = Producto::create($data)->load(self::RELACIONES);

        return response()->json($producto, 201);
    }

    public function show(Producto $producto)
    {
        return response()->json($producto->load(self::RELACIONES));
    }

    public function update(Request $request, Producto $producto)
    {
        $data = $this->validated($request, $producto);
        $motivo = $request->validate(['motivo_stock' => ['nullable', 'string', 'max:255']])['motivo_stock'] ?? null;
        InventarioService::con(
            ['tipo' => 'ajuste', 'referencia' => 'Edición de producto', 'nota' => $motivo],
            fn () => $producto->update($data)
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
            'cantidad' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);

        $producto = \Illuminate\Support\Facades\DB::transaction(function () use ($producto, $data) {
            $locked = Producto::lockForUpdate()->findOrFail($producto->id);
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

        return response()->json($producto);
    }

    public function destroy(Producto $producto)
    {
        $producto->delete();

        return response()->json(['message' => 'Producto eliminado']);
    }

    public function buscar(Request $request)
    {
        $request->validate(['q' => ['nullable', 'string', 'max:255']]);

        return $this->index($request);
    }

    public function importar(Request $request)
    {
        $request->validate([
            'productos'                   => ['required', 'array', 'min:1', 'max:5000'],
            'productos.*.nombre'          => ['required', 'string', 'max:255'],
            'productos.*.precio'          => ['nullable', 'numeric', 'min:0'],
            'productos.*.precio_mayoreo'  => ['nullable', 'numeric', 'min:0'],
            'productos.*.precio_compra'   => ['nullable', 'numeric', 'min:0'],
            'productos.*.stock'           => ['nullable', 'integer', 'min:0'],
            'productos.*.stock_minimo'    => ['nullable', 'integer', 'min:0'],
            'productos.*.codigo_barras'   => ['nullable', 'string', 'max:255'],
            'productos.*.categoria'       => ['nullable', 'string', 'max:255'],
            'productos.*.marca'           => ['nullable', 'string', 'max:255'],
            'productos.*.proveedor'       => ['nullable', 'string', 'max:255'],
            'productos.*.atributos'       => ['nullable', 'array'],
        ]);

        $creados      = 0;
        $actualizados = 0;
        $errores      = [];
        $catCache     = [];
        $marcaCache   = [];
        $provCache    = [];
        $sucursalId   = $this->sucursalId();

        // Kardex: altas y cambios de stock de esta importación quedan como 'importacion'.
        InventarioService::con(['tipo' => 'importacion', 'referencia' => 'Importación Excel'], function () use ($request, &$creados, &$actualizados, &$errores, &$catCache, &$marcaCache, &$provCache, $sucursalId) {
            foreach ($request->productos as $indm => $item) {
                try {
                    $categoriaId = null;
                    if (!empty($item['categoria'])) {
                        $nombre = trim($item['categoria']);
                        if (!isset($catCache[$nombre])) {
                            $catCache[$nombre] = Categoria::firstOrCreate(
                                ['nombre' => $nombre, 'sucursal_id' => $sucursalId],
                                ['descripcion' => null, 'color' => '#2563eb', 'activo' => true]
                            )->id;
                        }
                        $categoriaId = $catCache[$nombre];
                    }

                    $marcaId = null;
                    if (!empty($item['marca'])) {
                        $nombre = trim($item['marca']);
                        $marcaCache[$nombre] ??= Marca::firstOrCreate(
                            ['nombre' => $nombre, 'sucursal_id' => $sucursalId],
                            ['descripcion' => null, 'color' => '#6366f1', 'activo' => true]
                        )->id;
                        $marcaId = $marcaCache[$nombre];
                    }

                    $proveedorId = null;
                    if (!empty($item['proveedor'])) {
                        $nombre = trim($item['proveedor']);
                        if (!isset($provCache[$nombre])) {
                            $provCache[$nombre] = Proveedor::firstOrCreate(
                                ['nombre' => $nombre, 'sucursal_id' => $sucursalId],
                                ['activo' => true]
                            )->id;
                        }
                        $proveedorId = $provCache[$nombre];
                    }

                    $data = [
                        'nombre'        => $item['nombre'],
                        'precio'        => $item['precio'] ?? 0,
                        'precio_mayoreo' => $item['precio_mayoreo'] ?? null,
                        'precio_compra' => $item['precio_compra'] ?? 0,
                        'stock'         => $item['stock'] ?? 0,
                        'stock_minimo'  => $item['stock_minimo'] ?? 0,
                        'codigo_barras' => $item['codigo_barras'] ?? null,
                        'categoria_id'  => $categoriaId,
                        'proveedor_id'  => $proveedorId,
                        // Solo si el archivo trae marca: no borrar la marca de un producto existente.
                        ...($marcaId ? ['marca_id' => $marcaId] : []),
                        'sucursal_id'   => $sucursalId,
                        'activo'        => true,
                    ];

                    // Campos personalizados: se combinan con los que ya tenga el producto (no se borran los que no vienen).
                    $existente = !empty($item['codigo_barras']) ? Producto::where('codigo_barras', $item['codigo_barras'])->first() : null;
                    if (!empty($item['atributos'])) {
                        $data['atributos'] = self::normalizarAtributos($item['atributos'], $existente?->atributos ?? [], false) ?: null;
                    }

                    if (!empty($item['codigo_barras'])) {
                        $producto = Producto::updateOrCreate(
                            ['codigo_barras' => $item['codigo_barras']],
                            $data
                        );
                        $producto->wasRecentlyCreated ? $creados++ : $actualizados++;
                    } else {
                        Producto::create($data);
                        $creados++;
                    }
                } catch (\Exception $e) {
                    $errores[] = [
                        'fila'   => $indm + 1,
                        'nombre' => $item['nombre'] ?? '?',
                        'error'  => $e->getMessage(),
                    ];
                }
            }
        });

        return response()->json([
            'creados'     => $creados,
            'actualizados' => $actualizados,
            'errores'     => $errores,
        ]);
    }

    private function validated(Request $request, ?Producto $producto = null): array
    {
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
            'proveedor_id' => ['nullable', 'exists:proveedores,id'],
            'precio' => ['required', 'numeric', 'min:0'],
            'precio_mayoreo' => ['nullable', 'numeric', 'min:0'],
            'precio_compra' => ['nullable', 'numeric', 'min:0'],
            'stock' => ['required', 'integer', 'min:0'],
            'stock_minimo' => ['nullable', 'integer', 'min:0'],
            'unidad' => ['nullable', 'string', 'max:50'],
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
        $configuracion = \Illuminate\Support\Facades\Cache::get('ventas_configuracion', []);
        $impresion = $configuracion['impresion'] ?? [];

        $barcode = $producto->codigo_barras ?: 'PROD-' . str_pad($producto->id, 6, '0', STR_PAD_LEFT);
        $precio = number_format($producto->precio ?? 0, 2);

        try {
            $conexion = $impresion['conexion_tipo'] ?? 'red';
            $ip = $impresion['impresora_ip'] ?? '192.168.1.100';
            $puerto = (int) ($impresion['impresora_puerto'] ?? 9100);
            $dispositivo = $impresion['dispositivo_usb'] ?? '/dev/usb/lp0';
            $nombre = $impresion['impresora_nombre'] ?? 'Impresora';

            $connector = match ($conexion) {
                'red' => new \Mike42\Escpos\PrintConnectors\NetworkPrintConnector($ip, $puerto),
                'usb' => new \Mike42\Escpos\PrintConnectors\FilePrintConnector($dispositivo),
                'windows' => new \Mike42\Escpos\PrintConnectors\WindowsPrintConnector($nombre),
                default => new \Mike42\Escpos\PrintConnectors\NetworkPrintConnector($ip, $puerto),
            };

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
