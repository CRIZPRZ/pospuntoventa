<?php

namespace App\Services;

use App\Http\Controllers\Api\ProductoController;
use App\Models\Categoria;
use App\Models\ImportacionProducto;
use App\Models\ImportacionProductoItem;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\Proveedor;
use Illuminate\Support\Collection;
use App\Support\Cantidad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Importación de productos desde Excel: vista previa, carga y reversión.
 *
 * Reglas para no duplicar ni dañar:
 *  - Se busca solo en la sucursal donde se importa: por código de barras (sin ceros a la izquierda, que Excel quita)
 *    y, si el renglón no trae código, por nombre exacto. Si hay varios iguales no se adivina: es un error del renglón.
 *  - Un dato que no viene en el archivo no se toca.
 *  - Un producto solo se procesa una vez por carga (renglón repetido = error).
 */
class ImportacionProductosService
{
    private const REGLAS = [
        'nombre'            => ['required', 'string', 'max:255'],
        'precio'            => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        'precio_mayoreo'    => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        'mayoreo_desde'     => ['nullable', 'integer', 'min:0', 'max:9999', 'not_in:1'],
        'precio_compra'     => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        'stock'             => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        'stock_minimo'      => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        'unidad'            => ['nullable', 'string', 'max:50'], // pieza, kg, litro, metro (Cantidad::unidad)
        'codigo_barras'     => ['nullable', 'string', 'max:255'],
        'categoria'         => ['nullable', 'string', 'max:255'],
        'marca'             => ['nullable', 'string', 'max:255'],
        'proveedor'         => ['nullable', 'string', 'max:255'],
        'otros_proveedores' => ['nullable', 'string', 'max:1000'], // separados por ;
        'atributos'         => ['nullable', 'array'],
    ];

    private const DINERO = ['precio', 'precio_mayoreo', 'precio_compra'];
    private const CATALOGOS = ['categoria' => Categoria::class, 'marca' => Marca::class, 'proveedor' => Proveedor::class];

    /** Campos que se comparan y restauran uno por uno (proveedores y stock van aparte). */
    private const CAMPOS = ['nombre', 'codigo_barras', 'precio', 'precio_mayoreo', 'mayoreo_desde', 'precio_compra', 'stock_minimo', 'unidad', 'categoria_id', 'marca_id', 'activo', 'atributos'];

    private array $porCodigo = [];
    private array $porCodigoSinCeros = [];
    private array $porNombre = [];      // nombre => [id => tiene código]
    private array $granel = [];         // id => cómo se vende (kg, litro, metro, pieza)
    private array $tocados = [];        // productos que ya procesó esta carga
    private array $idsCatalogo = [];
    private array $catalogosCreados = [];

    public function __construct(private readonly ?int $sucursalId)
    {
    }

    /* ───────────── Vista previa ───────────── */

    /** Qué pasaría con estos renglones. No escribe nada. */
    public function previa(array $items): array
    {
        $this->indexar();
        [$filas, $errores] = $this->clasificar($items);
        $productos = Producto::with(['categoria:id,nombre', 'marca:id,nombre', 'proveedor:id,nombre', 'proveedores:id,nombre'])
            ->whereIn('id', array_filter(array_column($filas, 'producto_id')))->get()->keyBy('id');

        $nuevos = $sinPrecio = $sinCambios = 0;
        $cambios = [];
        $catalogos = ['categoria' => [], 'marca' => [], 'proveedor' => []];
        foreach ($filas as $f) {
            $item = $f['item'];
            foreach ($catalogos as $tipo => $_) {
                foreach ($this->nombresCatalogo($tipo, $item) as $nombre) {
                    $catalogos[$tipo][mb_strtolower($nombre)] = $nombre;
                }
            }
            $producto = $productos->get($f['producto_id']);
            if (!$producto) {
                $nuevos++;
                $sinPrecio += (float) ($item['precio'] ?? 0) > 0 ? 0 : 1;
                continue;
            }
            $dif = $this->diferencias($producto, $item);
            $dif ? $cambios[] = ['fila' => $f['fila'], 'nombre' => $producto->nombre, 'cambios' => $dif] : $sinCambios++;
        }
        foreach ($catalogos as $tipo => $nombres) {
            $existentes = $nombres ? $this->consultaCatalogo($tipo)->whereIn('nombre', $nombres)->pluck('nombre')->map(fn ($n) => mb_strtolower($n))->all() : [];
            $catalogos[$tipo] = array_values(array_diff_key($nombres, array_flip($existentes)));
        }

        return [
            'nuevos' => $nuevos, 'actualizados' => count($cambios), 'sin_cambios' => $sinCambios, 'sin_precio' => $sinPrecio,
            'errores' => $errores, 'cambios' => array_slice($cambios, 0, 50), 'catalogos_nuevos' => $catalogos,
        ];
    }

    /** [campo => [antes, después]] de lo que el renglón cambiaría. */
    private function diferencias(Producto $p, array $item): array
    {
        $dif = [];
        foreach (['nombre', ...self::DINERO, 'mayoreo_desde', 'stock', 'stock_minimo', 'unidad'] as $campo) {
            if (!isset($item[$campo])) {
                continue;
            }
            $dinero = in_array($campo, self::DINERO, true);
            $texto = in_array($campo, ['nombre', 'unidad'], true);
            $antes = $texto ? $p->$campo : ($dinero ? round((float) $p->$campo, 2) : Cantidad::num($p->$campo));
            $despues = $texto ? $item[$campo] : ($dinero ? round((float) $item[$campo], 2) : Cantidad::num($item[$campo]));
            if ($antes !== $despues) {
                $dif[$campo] = [$antes, $despues];
            }
        }
        if (isset($item['codigo_barras']) && !$p->codigo_barras) {
            $dif['codigo_barras'] = [null, $item['codigo_barras']];
        }
        foreach (array_keys(self::CATALOGOS) as $tipo) {
            if (isset($item[$tipo]) && mb_strtolower($item[$tipo]) !== mb_strtolower((string) $p->$tipo?->nombre)) {
                $dif[$tipo] = [$p->$tipo?->nombre, $item[$tipo]];
            }
        }
        $actuales = $p->proveedores->map(fn ($x) => mb_strtolower($x->nombre))->all();
        $otros = array_filter($this->otrosProveedores($item), fn ($n) => !in_array(mb_strtolower($n), $actuales, true));
        if ($otros) {
            $dif['otros_proveedores'] = [null, '+ ' . implode(', ', $otros)];
        }
        foreach ($item['atributos'] ?? [] as $id => $valor) {
            if (mb_strtolower((string) ($p->atributos[$id] ?? '')) !== mb_strtolower((string) $valor)) {
                $dif["campo:{$id}"] = [$p->atributos[$id] ?? null, $valor];
            }
        }

        return $dif;
    }

    /* ───────────── Importar ───────────── */

    /** Guarda los renglones dentro de la importación (un archivo grande llega en varias llamadas). */
    public function importar(ImportacionProducto $importacion, array $items): array
    {
        $this->indexar($importacion);
        $this->catalogosCreados = $importacion->catalogos ?? [];
        [$filas, $errores] = $this->clasificar($items);
        $creados = $actualizados = $sinCambios = 0;

        InventarioService::con(['tipo' => 'importacion', 'referencia' => "Importación Excel #{$importacion->id}"], function () use ($importacion, $filas, &$errores, &$creados, &$actualizados, &$sinCambios) {
            foreach ($filas as $f) {
                $catalogosAntes = [$this->idsCatalogo, $this->catalogosCreados];
                try {
                    $cambio = DB::transaction(fn () => $this->guardarFila($importacion, $f['item'], $f['producto_id']));
                    $f['producto_id'] ? $actualizados++ : $creados++;
                    $sinCambios += $cambio ? 0 : 1;
                } catch (\Throwable $e) {
                    // La transacción deshizo también las categorías/marcas/proveedores de este renglón.
                    [$this->idsCatalogo, $this->catalogosCreados] = $catalogosAntes;
                    Log::error('Importación de productos: renglón con error', ['importacion' => $importacion->id, 'fila' => $f['fila'], 'error' => $e->getMessage()]);
                    $errores[] = ['fila' => $f['fila'], 'nombre' => $f['item']['nombre'], 'error' => 'No se pudo guardar este renglón.'];
                }
            }
        });

        $importacion->update([
            'creados'      => (int) $importacion->creados + $creados,
            'actualizados' => (int) $importacion->actualizados + $actualizados - $sinCambios,
            'con_error'    => (int) $importacion->con_error + count($errores),
            'catalogos'    => $this->catalogosCreados,
        ]);

        return ['importacion_id' => $importacion->id, 'creados' => $creados, 'actualizados' => $actualizados, 'sin_cambios' => $sinCambios, 'errores' => $errores];
    }

    /** @return bool si el producto quedó distinto */
    private function guardarFila(ImportacionProducto $importacion, array $item, ?int $productoId): bool
    {
        $producto = $productoId ? Producto::lockForUpdate()->findOrFail($productoId) : null;
        $antes = $producto ? $this->foto($producto) : null;
        $stockAntes = $producto?->stock ?? 0;

        $data = array_intersect_key($item, array_flip(['nombre', ...self::DINERO, 'mayoreo_desde', 'stock', 'stock_minimo', 'unidad']));
        // El código guardado manda (Excel puede traerlo sin ceros a la izquierda); solo se pone si faltaba.
        if (isset($item['codigo_barras']) && !$producto?->codigo_barras) {
            $data['codigo_barras'] = $item['codigo_barras'];
        }
        foreach (array_keys(self::CATALOGOS) as $tipo) {
            if (isset($item[$tipo])) {
                $data["{$tipo}_id"] = $this->idCatalogo($tipo, $item[$tipo]);
            }
        }
        if (!empty($item['atributos'])) {
            $data['atributos'] = ProductoController::normalizarAtributos($item['atributos'], $producto?->atributos ?? [], false) ?: null;
        }

        if ($producto) {
            $producto->update($data);
        } else {
            $producto = Producto::create($data + ['precio' => 0, 'precio_compra' => 0, 'stock' => 0, 'stock_minimo' => 0, 'sucursal_id' => $this->sucursalId, 'activo' => true]);
        }

        // La importación solo agrega proveedores; quitar se hace en el formulario.
        foreach ($this->otrosProveedores($item) as $nombre) {
            $id = $this->idCatalogo('proveedor', $nombre);
            $producto->proveedor_id ? $producto->ligarProveedor($id) : $producto->update(['proveedor_id' => $id]);
        }

        $producto = $producto->fresh();
        $despues = $this->foto($producto);
        $importacion->items()->create([
            'producto_id'   => $producto->id,
            'accion'        => $antes ? 'actualizado' : 'creado',
            'antes'         => $antes,
            'despues'       => $despues,
            'stock_delta'   => Cantidad::num($producto->stock - $stockAntes),
            'movimiento_id' => (int) DB::table('inventario_movimientos')->where('producto_id', $producto->id)->max('id'),
        ]);

        return !self::igual($antes, $despues) || $producto->stock !== $stockAntes;
    }

    /* ───────────── Emparejar renglones ───────────── */

    private function indexar(?ImportacionProducto $importacion = null): void
    {
        Producto::query()->when($this->sucursalId, fn ($q, $id) => $q->where('sucursal_id', $id))
            ->orderBy('id')->toBase()->get(['id', 'nombre', 'codigo_barras', 'unidad'])
            ->each(function ($p) {
                $this->indexarProducto($p->id, $p->nombre, $p->codigo_barras);
                $this->granel[$p->id] = $p->unidad;
            });
        $this->tocados = $importacion ? $importacion->items()->pluck('producto_id')->flip()->all() : [];
    }

    private function indexarProducto(int|string $id, string $nombre, ?string $codigo): void
    {
        $codigo = trim((string) $codigo);
        if ($codigo !== '') {
            $this->porCodigo[$codigo][] = $id;
            $this->porCodigoSinCeros[self::sinCeros($codigo)][] = $id;
        }
        $this->porNombre[self::clave($nombre)][$id] = $codigo !== '';
    }

    /** @return array{0: array<int, array{fila:int, item:array, producto_id:?int}>, 1: array} renglones válidos y errores */
    private function clasificar(array $items): array
    {
        $filas = $errores = [];
        foreach (array_values($items) as $i => $item) {
            $item = is_array($item) ? $item : [];
            $fila = (int) ($item['fila'] ?? $i + 1);
            $item = array_filter(
                array_map(fn ($v) => is_string($v) ? trim($v) : $v, array_intersect_key($item, self::REGLAS)),
                fn ($v) => $v !== null && $v !== ''
            );
            $v = Validator::make($item, self::REGLAS);
            $error = $v->fails() ? $v->errors()->first() : null;
            $id = null;
            if (!$error) {
                [$id, $error] = $this->buscar($item);
            }
            if (isset($item['unidad'])) {
                $item['unidad'] = Cantidad::unidad($item['unidad']);
                if ($item['unidad'] === null) {
                    unset($item['unidad']); // no se reconoce: se queda como estaba
                }
            }
            if (!$error && is_float(Cantidad::num($item['stock'] ?? 0)) && !Cantidad::esGranel($item['unidad'] ?? $this->granel[$id ?? 0] ?? null)) {
                $error = "Las existencias traen fracción ({$item['stock']}), pero se vende por pieza. Agrega la columna \"Se vende por\" con kg.";
            }
            if (!$error && $id && isset($this->tocados[$id])) {
                $error = 'Está repetido en el archivo; solo se tomó el primer renglón.';
            }
            if ($error) {
                $errores[] = ['fila' => $fila, 'nombre' => is_string($item['nombre'] ?? null) ? $item['nombre'] : '?', 'error' => $error];
                continue;
            }

            // Desde aquí el producto ya "existe" para los renglones siguientes; uno nuevo lleva una llave provisional.
            $llave = $id ?? "nuevo:{$i}";
            $this->tocados[$llave] = true;
            if (!is_int($llave)) {
                $this->indexarProducto($llave, $item['nombre'], $item['codigo_barras'] ?? null);
            } elseif (isset($item['codigo_barras']) && !($this->porCodigo[$item['codigo_barras']] ?? null)) {
                $this->indexarProducto($llave, $item['nombre'], $item['codigo_barras']);
            }
            $filas[] = ['fila' => $fila, 'item' => $item, 'producto_id' => $id];
        }

        return [$filas, $errores];
    }

    /** @return array{0: int|string|null, 1: ?string} id del producto (null = nuevo) y error */
    private function buscar(array $item): array
    {
        $mismos = $this->porNombre[self::clave($item['nombre'])] ?? [];
        if (isset($item['codigo_barras'])) {
            $ids = $this->porCodigo[$item['codigo_barras']] ?? $this->porCodigoSinCeros[self::sinCeros($item['codigo_barras'])] ?? [];
            if (count($ids) > 1) {
                return [null, 'Hay ' . count($ids) . ' productos con ese código de barras. Corrígelos en Productos y vuelve a cargar este renglón.'];
            }
            // Código que no existe: si ya está el producto con ese nombre y sin código, se le pone en vez de duplicarlo.
            $sinCodigo = array_keys(array_filter($mismos, fn ($tieneCodigo, $id) => !$tieneCodigo && !isset($this->tocados[$id]), ARRAY_FILTER_USE_BOTH));
            return [$ids[0] ?? (count($sinCodigo) === 1 ? $sinCodigo[0] : null), null];
        }
        if (count($mismos) > 1) {
            return [null, 'Hay ' . count($mismos) . ' productos con ese nombre. Agrega el código de barras para saber cuál es.'];
        }

        return [array_key_first($mismos), null];
    }

    private static function clave(string $nombre): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($nombre)));
    }

    private static function sinCeros(string $codigo): string
    {
        return ctype_digit($codigo) ? (ltrim($codigo, '0') ?: $codigo) : $codigo;
    }

    /* ───────────── Categorías, marcas y proveedores ───────────── */

    private function consultaCatalogo(string $tipo)
    {
        return self::CATALOGOS[$tipo]::query()->when($this->sucursalId, fn ($q, $id) => $q->where('sucursal_id', $id));
    }

    private function idCatalogo(string $tipo, string $nombre): int
    {
        return $this->idsCatalogo[$tipo][mb_strtolower($nombre)] ??= (function () use ($tipo, $nombre) {
            $id = $this->consultaCatalogo($tipo)->where('nombre', $nombre)->value('id');
            if ($id) {
                return $id;
            }
            $extra = ['categoria' => ['color' => '#2563eb'], 'marca' => ['color' => '#6366f1'], 'proveedor' => []][$tipo];
            $id = self::CATALOGOS[$tipo]::create(['nombre' => $nombre, 'sucursal_id' => $this->sucursalId, 'activo' => true] + $extra)->id;
            $this->catalogosCreados[$tipo][] = $id;
            return $id;
        })();
    }

    /** @return string[] */
    private function otrosProveedores(array $item): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(';', $item['otros_proveedores'] ?? '')), fn ($n) => $n !== '')));
    }

    private function nombresCatalogo(string $tipo, array $item): array
    {
        return [...(isset($item[$tipo]) ? [$item[$tipo]] : []), ...($tipo === 'proveedor' ? $this->otrosProveedores($item) : [])];
    }

    /* ───────────── Revertir ───────────── */

    /** Datos del producto en formato comparable entre momentos y motores de BD. */
    private function foto(Producto $p): array
    {
        $foto = [];
        foreach (self::CAMPOS as $campo) {
            $valor = $p->$campo;
            $foto[$campo] = match (true) {
                $valor === null => null,
                in_array($campo, self::DINERO, true) => number_format((float) $valor, 2, '.', ''),
                $campo === 'unidad' => Cantidad::esGranel($valor) ? $valor : null, // null = pieza (cargas anteriores no lo guardaban)
                $campo === 'stock_minimo' => Cantidad::num($valor),
                in_array($campo, ['mayoreo_desde', 'categoria_id', 'marca_id'], true) => (int) $valor,
                default => $valor,
            };
        }
        $foto['proveedor_id'] = $p->proveedor_id ? (int) $p->proveedor_id : null;
        $foto['proveedores'] = DB::table('producto_proveedor')->where('producto_id', $p->id)->orderBy('proveedor_id')->get()
            ->map(fn ($x) => ['id' => (int) $x->proveedor_id, 'costo' => $x->ultimo_costo === null ? null : (float) $x->ultimo_costo])->all();

        return $foto;
    }

    private static function igual(mixed $a, mixed $b): bool
    {
        // MySQL reordena las llaves de un JSON y 5.0 vuelve como 5.
        $norm = function (mixed $v) {
            $v = json_decode(json_encode($v), true);
            if (is_array($v)) {
                ksort($v);
            }
            return json_encode($v);
        };

        return $norm($a) === $norm($b);
    }

    private static function mismosProveedores(array $a, array $b): bool
    {
        $ids = fn ($f) => collect($f['proveedores'] ?? [])->pluck('id')->sort()->values()->all();
        return ($a['proveedor_id'] ?? null) === ($b['proveedor_id'] ?? null) && $ids($a) === $ids($b);
    }

    /**
     * Qué haría la reversión, producto por producto:
     * eliminar | restaurar | conservar (con `motivo`). En `restaurar`, `campos` son los que vuelven y `stock` la existencia final
     * (null = no se toca).
     */
    public function plan(ImportacionProducto $importacion): Collection
    {
        $con = fn (callable $fn) => DB::table('importacion_producto_items as i')->where('i.importacion_id', $importacion->id)
            ->whereExists($fn)->pluck('i.producto_id')->flip();

        $posteriores = $con(fn ($q) => $q->selectRaw('1')->from('importacion_producto_items as s')
            ->join('importaciones_productos as ip', 'ip.id', '=', 's.importacion_id')
            ->whereNull('ip.revertida_at')->whereColumn('s.producto_id', 'i.producto_id')->whereColumn('s.importacion_id', '>', 'i.importacion_id'));
        $movimientos = $con(fn ($q) => $q->selectRaw('1')->from('inventario_movimientos as m')
            ->whereColumn('m.producto_id', 'i.producto_id')->whereColumn('m.id', '>', 'i.movimiento_id')->where('m.tipo', '<>', 'importacion'));
        // Alguien contó y escribió la existencia a mano (o ML la fijó): ese número manda.
        $stockFijado = $con(fn ($q) => $q->selectRaw('1')->from('inventario_movimientos as m')
            ->whereColumn('m.producto_id', 'i.producto_id')->whereColumn('m.id', '>', 'i.movimiento_id')
            ->where(fn ($w) => $w->where('m.tipo', 'ajuste')->orWhere('m.nota', 'like', 'Stock sincronizado%')));
        $usados = collect(['venta_items', 'cotizacion_items', 'pedido_items', 'producto_meli'])
            ->map(fn ($tabla) => $con(fn ($q) => $q->selectRaw('1')->from("{$tabla} as u")->whereColumn('u.producto_id', 'i.producto_id')))
            ->push($con(fn ($q) => $q->selectRaw('1')->from('producto_kit as k')->join('productos as pk', 'pk.id', '=', 'k.kit_id')
                ->whereNull('pk.deleted_at')->whereColumn('k.producto_id', 'i.producto_id')))
            ->reduce(fn ($todos, $ids) => $todos->union($ids), collect());

        return $importacion->items()->orderBy('id')->get()->chunk(500)->flatMap(function ($items) use ($posteriores, $movimientos, $stockFijado, $usados) {
            $productos = Producto::whereIn('id', $items->pluck('producto_id'))->get()->keyBy('id');

            return $items->map(function (ImportacionProductoItem $item) use ($productos, $posteriores, $movimientos, $stockFijado, $usados) {
                $p = $productos->get($item->producto_id);
                $paso = ['item' => $item, 'producto' => $p, 'nombre' => $p?->nombre ?? $item->despues['nombre']];
                $conservar = fn (string $motivo) => $paso + ['accion' => 'conservar', 'motivo' => $motivo];

                if (!$p) {
                    return $paso + ['accion' => 'omitir']; // ya lo eliminaron
                }
                if ($posteriores->has($p->id)) {
                    return $conservar('Otra importación más nueva lo cambió');
                }

                $actual = $this->foto($p);
                $editados = array_values(array_filter(self::CAMPOS, fn ($c) => !self::igual($actual[$c], $item->despues[$c] ?? null)));
                $provsIntactos = self::mismosProveedores($actual, $item->despues);

                if ($item->accion === 'creado') {
                    return match (true) {
                        $usados->has($p->id) || $movimientos->has($p->id) => $conservar('Ya tiene ventas, otros movimientos o está en un kit'),
                        $editados || !$provsIntactos || $p->imagen => $conservar('Lo editaron después de importarlo'),
                        default => $paso + ['accion' => 'eliminar'],
                    };
                }

                if (!$item->stock_delta && self::igual($item->antes, $item->despues)) {
                    return $paso + ['accion' => 'omitir']; // el archivo no le cambió nada
                }

                $campos = array_values(array_filter(self::CAMPOS, fn ($c) => !in_array($c, $editados, true) && !self::igual($item->antes[$c] ?? null, $actual[$c])));
                return $paso + [
                    'accion'      => 'restaurar',
                    'campos'      => $campos,
                    'proveedores' => $provsIntactos && !self::igual($item->antes['proveedores'], $actual['proveedores']) || ($provsIntactos && $item->antes['proveedor_id'] !== $actual['proveedor_id']),
                    'stock'       => $item->stock_delta && !$stockFijado->has($p->id) ? max(0, Cantidad::num($p->stock - $item->stock_delta)) : null,
                    'motivo'      => $editados || !$provsIntactos || ($item->stock_delta && $stockFijado->has($p->id)) ? 'Se respetan los cambios hechos a mano después' : null,
                ];
            });
        })->values();
    }

    public static function resumen(Collection $plan): array
    {
        $lista = fn ($pasos) => $pasos->map(fn ($p) => ['producto_id' => $p['item']->producto_id, 'nombre' => $p['nombre'], 'motivo' => $p['motivo']])->take(100)->values()->all();
        $conservados = $plan->where('accion', 'conservar');
        $restaurar = $plan->where('accion', 'restaurar');

        return [
            'eliminar'           => $plan->where('accion', 'eliminar')->count(),
            'restaurar'          => $restaurar->count(),
            'conservar'          => $conservados->count(),
            'conservados'        => $lista($conservados),
            'con_cambios_a_mano' => $lista($restaurar->whereNotNull('motivo')),
        ];
    }

    /** Deshace la importación. Todo o nada. */
    public function revertir(ImportacionProducto $importacion, ?int $userId): array
    {
        // Fuera de la transacción: en MySQL la primera lectura normal fija lo que se ve después, y el stock
        // debe leerse ya con los productos bloqueados (una venta a la mitad lo cambiaría).
        $ids = $importacion->items()->orderBy('producto_id')->pluck('producto_id');

        return DB::transaction(function () use ($importacion, $userId, $ids) {
            $importacion = ImportacionProducto::lockForUpdate()->findOrFail($importacion->id);
            abort_if($importacion->revertida_at !== null, 422, 'Esta importación ya se revirtió.');

            $ids->chunk(500)->each(fn ($parte) => Producto::whereIn('id', $parte)->lockForUpdate()->pluck('id'));
            $plan = $this->plan($importacion);

            InventarioService::con(['tipo' => 'importacion', 'referencia' => "Reversión de importación #{$importacion->id}", 'user_id' => $userId], function () use ($plan) {
                foreach ($plan as $paso) {
                    match ($paso['accion']) {
                        'eliminar'  => $paso['producto']->delete(),
                        'restaurar' => $this->restaurar($paso),
                        'conservar' => $this->heredar($paso['item']),
                        default     => null,
                    };
                }
            });
            $this->borrarCatalogosSinUso($importacion->catalogos ?? []);

            $resumen = self::resumen($plan);
            $importacion->update(['revertida_at' => now(), 'revertida_por' => $userId, 'resultado' => $resumen]);

            return $resumen;
        });
    }

    private function restaurar(array $paso): void
    {
        /** @var Producto $p */
        $p = $paso['producto'];
        $antes = $paso['item']->antes;
        $data = array_intersect_key($antes, array_flip($paso['campos']));
        foreach (['categoria_id' => Categoria::class, 'marca_id' => Marca::class] as $campo => $modelo) {
            if (!empty($data[$campo]) && !$modelo::whereKey($data[$campo])->exists()) {
                $data[$campo] = null; // la borraron después
            }
        }
        if (array_key_exists('unidad', $data)) {
            $data['unidad'] ??= 'pieza';
        }
        if ($paso['stock'] !== null) {
            $data['stock'] = $paso['stock'];
        }
        if ($data) {
            $p->update($data);
        }
        if ($paso['proveedores']) {
            $existen = Proveedor::whereIn('id', array_column($antes['proveedores'], 'id'))->pluck('id')->all();
            $costos = array_filter(array_column($antes['proveedores'], 'costo', 'id'), fn ($id) => in_array($id, $existen, true), ARRAY_FILTER_USE_KEY);
            $p->guardarProveedores($antes['proveedor_id'], $costos);
        }
    }

    /**
     * Si una importación más nueva también tocó el producto, aquí no se cambia nada, pero esa importación debe
     * recordar el estado de ANTES de esta; si no, al revertirla volverían los datos malos que aquí se quitan.
     */
    private function heredar(ImportacionProductoItem $item): void
    {
        $siguiente = ImportacionProductoItem::where('producto_id', $item->producto_id)->where('importacion_id', '>', $item->importacion_id)
            ->whereIn('importacion_id', ImportacionProducto::whereNull('revertida_at')->select('id'))->orderBy('importacion_id')->first();
        if (!$siguiente) {
            return;
        }
        $stockFijado = DB::table('inventario_movimientos')->where('producto_id', $item->producto_id)->where('tipo', 'ajuste')
            ->whereBetween('id', [$item->movimiento_id + 1, $siguiente->movimiento_id])->exists();

        $antes = $siguiente->antes;
        if ($item->antes) {
            foreach (self::CAMPOS as $c) {
                if (self::igual($antes[$c] ?? null, $item->despues[$c] ?? null)) {
                    $antes[$c] = $item->antes[$c] ?? null;
                }
            }
            if (self::mismosProveedores($antes, $item->despues)) {
                $antes = ['proveedor_id' => $item->antes['proveedor_id'], 'proveedores' => $item->antes['proveedores']] + $antes;
            }
        }
        $siguiente->update([
            'accion'      => $item->accion,
            'antes'       => $item->antes ? $antes : null,
            'stock_delta' => $siguiente->stock_delta + ($stockFijado ? 0 : $item->stock_delta),
            // Si el producto nació en esta, cuenta todo lo que le pasó desde entonces.
            'movimiento_id' => $item->antes ? $siguiente->movimiento_id : $item->movimiento_id,
        ]);
    }

    /** Quita las categorías, marcas y proveedores que creó la importación y que ya nadie usa. */
    private function borrarCatalogosSinUso(array $catalogos): void
    {
        foreach ($catalogos as $tipo => $ids) {
            $enUso = fn (string $tabla) => DB::table($tabla)->whereIn('proveedor_id', $ids)->pluck('proveedor_id');
            $usados = $tipo === 'proveedor'
                ? DB::table('producto_proveedor as pp')->join('productos as p', 'p.id', '=', 'pp.producto_id')->whereNull('p.deleted_at')
                    ->whereIn('pp.proveedor_id', $ids)->pluck('pp.proveedor_id')
                    ->merge($enUso('pagos_proveedores'))->merge($enUso('entradas_mercancia'))->merge($enUso('producto_codigos_proveedor'))
                : Producto::whereIn("{$tipo}_id", $ids)->pluck("{$tipo}_id");
            self::CATALOGOS[$tipo]::whereIn('id', array_diff($ids, $usados->all()))->get()->each->delete();
        }
    }
}
