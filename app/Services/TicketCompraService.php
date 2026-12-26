<?php

namespace App\Services;

use App\Models\EntradaMercancia;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\ProductoCodigoProveedor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Surtido desde la foto de un ticket de proveedor:
 *  1. emparejar(): cada renglón leído se liga a un producto por código de barras,
 *     por código aprendido del proveedor o se sugieren productos por nombre.
 *  2. confirmar(): con lo que el usuario revisó, crea los productos nuevos,
 *     aprende los códigos del proveedor y registra UNA entrada de mercancía.
 */
class TicketCompraService
{
    public function __construct(private InventarioService $inventario)
    {
    }

    /** Código comparable: solo letras/dígitos en mayúsculas y sin ceros a la izquierda (UPC-12 vs EAN-13). */
    public static function normalizarCodigo(?string $codigo): string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $codigo));
        $sinCeros = ltrim($c, '0');
        return $sinCeros === '' ? $c : $sinCeros;
    }

    public static function normalizarTexto(?string $texto): string
    {
        $t = Str::lower(Str::ascii((string) $texto));
        $t = preg_replace('/[^a-z0-9]+/', ' ', $t);
        return trim(preg_replace('/\s+/', ' ', $t));
    }

    /** Clave con la que se aprende un renglón: su código, o su descripción si no trae código. */
    public static function clave(?string $codigo, ?string $descripcion): ?string
    {
        $c = self::normalizarCodigo($codigo);
        if ($c !== '') {
            return mb_substr($c, 0, 191);
        }
        $d = self::normalizarTexto($descripcion);
        return $d !== '' ? mb_substr('d:' . $d, 0, 191) : null;
    }

    /**
     * @param  array<int, array{codigo:?string, descripcion:string, cantidad:?float, precio_unitario:?float, importe:?float}>  $lineas
     */
    public function emparejar(array $lineas, ?int $proveedorId, ?int $sucursalId): array
    {
        $base = fn () => Producto::where('es_kit', false)->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId));

        // 1) Código de barras / código interno exacto (una sola consulta para todo el ticket).
        $variantes = [];
        foreach ($lineas as $l) {
            $raw = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($l['codigo'] ?? '')));
            if ($raw === '') {
                continue;
            }
            $n = self::normalizarCodigo($raw);
            array_push($variantes, $raw, $n, '0' . $n, '00' . $n);
        }
        $porCodigo = [];
        if ($variantes) {
            $variantes = array_values(array_unique($variantes));
            $base()->where(fn ($q) => $q->whereIn('codigo_barras', $variantes)->orWhereIn('codigo', $variantes))
                ->get()
                ->each(function (Producto $p) use (&$porCodigo) {
                    foreach ([$p->codigo_barras, $p->codigo] as $c) {
                        if ($c) {
                            $porCodigo[self::normalizarCodigo($c)] ??= $p;
                        }
                    }
                });
        }

        // 2) Códigos aprendidos de tickets anteriores (primero los de este proveedor).
        $claves = collect($lineas)->map(fn ($l) => self::clave($l['codigo'] ?? null, $l['descripcion'] ?? null))->filter()->unique()->values();
        $aprendidos = [];
        if ($claves->isNotEmpty()) {
            ProductoCodigoProveedor::whereIn('clave', $claves)
                ->orderByRaw('proveedor_id = ? desc', [(int) $proveedorId])
                ->orderByDesc('updated_at')
                ->get()
                ->each(function ($m) use (&$aprendidos) {
                    $aprendidos[$m->clave] ??= $m->producto_id;
                });
        }
        $productosAprendidos = $aprendidos
            ? $base()->whereIn('id', array_values($aprendidos))->get()->keyBy('id')
            : collect();

        // Marcas leídas por la IA → marca existente del catálogo (sin acentos/mayúsculas).
        $marcas = Marca::query()->get(['id', 'nombre'])->keyBy(fn ($m) => self::normalizarTexto($m->nombre));

        $resultado = [];
        foreach ($lineas as $i => $l) {
            $producto = null;
            $metodo = null;
            $sugerencias = [];

            $n = self::normalizarCodigo($l['codigo'] ?? null);
            if ($n !== '' && isset($porCodigo[$n])) {
                $producto = $porCodigo[$n];
                $metodo = 'codigo';
            }
            if (!$producto) {
                $clave = self::clave($l['codigo'] ?? null, $l['descripcion'] ?? null);
                if ($clave && isset($aprendidos[$clave]) && $productosAprendidos->has($aprendidos[$clave])) {
                    $producto = $productosAprendidos->get($aprendidos[$clave]);
                    $metodo = 'aprendido';
                }
            }
            if (!$producto) {
                $sugerencias = $this->sugerirPorNombre((string) ($l['descripcion'] ?? ''), $base);
                if ($sugerencias && $sugerencias[0]['score'] >= 0.6) {
                    $metodo = 'nombre';
                }
            }

            $cantidad = $l['cantidad'];
            $precio = $l['precio_unitario'];
            $importe = $l['importe'];
            if ($precio === null && $cantidad && $importe !== null) {
                $precio = round($importe / $cantidad, 2);
            }
            if ($cantidad === null && $precio && $importe !== null) {
                $cantidad = round($importe / $precio, 3);
            }
            $revisar = $cantidad === null || $precio === null
                || (floor((float) $cantidad) != (float) $cantidad && !\App\Support\Cantidad::esGranel($producto?->unidad))
                || ($importe !== null && abs($cantidad * $precio - $importe) > 0.05);

            $resultado[] = [
                'idx'             => $i,
                'codigo'          => $l['codigo'],
                'descripcion'     => $l['descripcion'],
                'cantidad'        => $cantidad,
                'precio_unitario' => $precio,
                'importe'         => $importe,
                'revisar'         => $revisar,
                'marca'           => self::resolverMarca($l['marca'] ?? null, $marcas),
                'metodo'          => $metodo,
                'producto'        => $producto ? self::resumen($producto) : ($metodo === 'nombre' ? $sugerencias[0]['producto'] : null),
                'sugerencias'     => array_map(fn ($s) => $s['producto'] + ['score' => round($s['score'], 2)], $sugerencias),
            ];
        }

        return $resultado;
    }

    /** {id, nombre} si la marca ya existe; {id: null, nombre} si es nueva; null si no se leyó. */
    private static function resolverMarca(?string $nombre, Collection $marcas): ?array
    {
        $n = self::normalizarTexto($nombre);
        if ($n === '') {
            return null;
        }
        $m = $marcas->get($n);
        return $m ? ['id' => $m->id, 'nombre' => $m->nombre] : ['id' => null, 'nombre' => trim((string) $nombre)];
    }

    /** Hasta 3 productos con nombre parecido a la descripción del ticket. */
    private function sugerirPorNombre(string $descripcion, \Closure $base): array
    {
        $texto = self::normalizarTexto($descripcion);
        $tokens = collect(explode(' ', $texto))
            ->filter(fn ($t) => mb_strlen($t) >= 3 && !ctype_digit($t))
            ->unique()
            ->sortByDesc(fn ($t) => mb_strlen($t))
            ->take(4)
            ->values();
        if ($tokens->isEmpty()) {
            return [];
        }

        $candidatos = $base()
            ->where(function ($q) use ($tokens) {
                foreach ($tokens as $t) {
                    $q->orWhere('nombre', 'like', '%' . addcslashes($t, '%_\\') . '%');
                }
            })
            ->limit(60)
            ->get();

        $tokensTicket = collect(explode(' ', $texto))->filter(fn ($t) => mb_strlen($t) >= 2)->unique();

        return $candidatos
            ->map(function (Producto $p) use ($texto, $tokensTicket) {
                $nombre = self::normalizarTexto($p->nombre);
                $tokensProd = collect(explode(' ', $nombre))->filter(fn ($t) => mb_strlen($t) >= 2)->unique();
                $comunes = $tokensTicket->intersect($tokensProd)->count();
                $jaccard = $comunes / max(1, $tokensTicket->merge($tokensProd)->unique()->count());
                $cobertura = $comunes / max(1, $tokensProd->count());
                similar_text($texto, $nombre, $pct);
                $score = 0.4 * $cobertura + 0.3 * $jaccard + 0.3 * ($pct / 100);
                return ['producto' => self::resumen($p), 'score' => $score];
            })
            ->filter(fn ($s) => $s['score'] >= 0.25)
            ->sortByDesc('score')
            ->take(3)
            ->values()
            ->all();
    }

    public static function resumen(Producto $p): array
    {
        return [
            'id'            => $p->id,
            'nombre'        => $p->nombre,
            'codigo_barras' => $p->codigo_barras,
            'codigo'        => $p->codigo,
            'stock'         => $p->stock,
            'unidad'        => $p->unidad,
            'precio'        => (float) $p->precio,
            'precio_compra' => (float) $p->precio_compra,
            'categoria_id'  => $p->categoria_id,
            'marca_id'      => $p->marca_id,
        ];
    }

    /**
     * @param  array<int, array{producto_id?:?int, nuevo?:?array, cantidad:int|float, costo_unitario?:?float, codigo_ticket?:?string, descripcion_ticket?:?string}>  $lineas
     * @return array{entrada: EntradaMercancia, creados: int, aprendidos: int}
     */
    public function confirmar(array $lineas, ?int $proveedorId, ?string $nota, bool $actualizarCosto, ?int $userId, ?int $categoriaDefault = null): array
    {
        return DB::transaction(function () use ($lineas, $proveedorId, $nota, $actualizarCosto, $userId, $categoriaDefault) {
            $items = [];
            $creados = 0;
            $aprendidos = 0;

            foreach ($lineas as $l) {
                $ligar = true;
                $costo = isset($l['costo_unitario']) && $l['costo_unitario'] !== null ? round((float) $l['costo_unitario'], 2) : null;

                if (!empty($l['producto_id'])) {
                    $productoId = (int) $l['producto_id'];
                    // Cambios al producto existente elegidos al revisar el ticket:
                    // precio de venta nuevo (subió el costo) y categoría/marca (si la llave viene; null = quitar).
                    $cambios = [];
                    if (isset($l['precio_venta']) && $l['precio_venta'] !== null) {
                        $cambios['precio'] = round((float) $l['precio_venta'], 2);
                    }
                    foreach (['categoria_id', 'marca_id'] as $campo) {
                        if (array_key_exists($campo, $l)) {
                            $cambios[$campo] = $l[$campo] ? (int) $l[$campo] : null;
                        }
                    }
                    if ($cambios) {
                        $producto = Producto::findOrFail($productoId);
                        $producto->fill($cambios);
                        if ($producto->isDirty()) {
                            InventarioService::con(['referencia' => 'Ticket del proveedor'], fn () => $producto->save());
                        }
                    }
                } else {
                    $n = $l['nuevo'];
                    // Marca: id del catálogo, o nombre (se crea si no existe, igual que en el alta de productos).
                    $marcaId = $n['marca_id'] ?? null;
                    if (!$marcaId && !empty($n['marca'])) {
                        $nombreMarca = trim($n['marca']);
                        $marcaId = Marca::query()->get(['id', 'nombre'])
                            ->first(fn ($m) => self::normalizarTexto($m->nombre) === self::normalizarTexto($nombreMarca))?->id
                            ?? Marca::create(['nombre' => $nombreMarca, 'sucursal_id' => app()->bound('sucursal_id') ? app('sucursal_id') : null, 'activo' => true])->id;
                    }
                    $producto = Producto::create([
                        'nombre'        => trim($n['nombre']),
                        'codigo_barras' => !empty($n['codigo_barras']) ? trim($n['codigo_barras']) : null,
                        'marca_id'      => $marcaId,
                        // Si el renglón trae la llave (aunque sea null = "sin …") manda el renglón; si no, el general.
                        'categoria_id'  => array_key_exists('categoria_id', $n) ? $n['categoria_id'] : $categoriaDefault,
                        'proveedor_id'  => array_key_exists('proveedor_id', $n) ? $n['proveedor_id'] : $proveedorId,
                        'precio'        => (float) $n['precio'],
                        'precio_compra' => $costo ?? 0,
                        'stock'         => 0,
                        'unidad'        => $n['unidad'] ?? 'pieza',
                        'activo'        => true,
                        'control_stock' => true,
                    ]);
                    $productoId = $producto->id;
                    // Si en el renglón se eligió otro proveedor (o "sin proveedor"), no agregar el del ticket.
                    $ligar = (int) $producto->proveedor_id === (int) $proveedorId;
                    $creados++;
                }

                $clave = self::clave($l['codigo_ticket'] ?? null, $l['descripcion_ticket'] ?? null);
                if ($clave) {
                    ProductoCodigoProveedor::updateOrCreate(
                        ['empresa_id' => app('tenant_id'), 'proveedor_id' => (int) $proveedorId, 'clave' => $clave],
                        ['producto_id' => $productoId, 'descripcion' => isset($l['descripcion_ticket']) ? mb_substr($l['descripcion_ticket'], 0, 255) : null],
                    );
                    $aprendidos++;
                }

                $items[] = ['producto_id' => $productoId, 'cantidad' => $l['cantidad'], 'costo_unitario' => $costo, 'ligar_proveedor' => $ligar];
            }

            $entrada = $this->inventario->registrarEntrada($items, $proveedorId, $nota, $actualizarCosto, $userId);

            return ['entrada' => $entrada, 'creados' => $creados, 'aprendidos' => $aprendidos];
        });
    }

    /** Totales leídos vs. suma de renglones, para avisar si algo se leyó mal. */
    public static function cuadre(array $lineas, ?float $total, ?float $articulos): array
    {
        $suma = round(collect($lineas)->sum(fn ($l) => $l['importe'] ?? (($l['cantidad'] ?? 0) * ($l['precio_unitario'] ?? 0))), 2);
        $piezas = (float) collect($lineas)->sum(fn ($l) => $l['cantidad'] ?? 0);
        return [
            'total_ticket'     => $total,
            'suma_renglones'   => $suma,
            'cuadra_total'     => $total === null ? null : abs($total - $suma) <= 1.0,
            'articulos_ticket' => $articulos,
            'suma_piezas'      => $piezas,
            'cuadra_piezas'    => $articulos === null ? null : abs($articulos - $piezas) < 0.01,
        ];
    }
}
