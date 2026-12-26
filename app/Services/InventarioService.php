<?php

namespace App\Services;

use App\Models\Configuracion;
use Illuminate\Support\Facades\Cache;
use App\Models\EntradaMercancia;
use App\Jobs\SubirExistenciaMercadoLibre;
use App\Models\InventarioMovimiento;
use App\Models\MercadoLibreConfig;
use App\Models\Producto;
use App\Models\ProductoNegado;
use Illuminate\Support\Facades\DB;

/**
 * Kardex de inventario.
 *
 * TODO cambio de stock de un Producto queda registrado: el observer del modelo
 * (Producto::booted → created/updated) llama a registrarCambio(). Así ningún
 * camino nuevo que toque stock (venta, import, ML, edición…) puede saltarse el
 * historial. Cada camino solo declara su contexto con InventarioService::con():
 *
 *   InventarioService::con(['tipo' => 'venta', 'referencia' => $folio], fn () => $p->decrement('stock', 2));
 *
 * Sin contexto, un alta cuenta como 'inicial' y una edición como 'ajuste'.
 */
class InventarioService
{
    /** Stock mínimo general si el negocio no eligió otro en Configuración → Inventario. */
    public const STOCK_MINIMO_DEFAULT = 1;

    /** `config.inventario.stock_minimo` del negocio (por empresa, no por sucursal). */
    public static function stockMinimoGeneral(?int $empresaId = null): int
    {
        $empresaId ??= app()->bound('tenant_id') ? app('tenant_id') : null;
        if (! $empresaId) {
            return self::STOCK_MINIMO_DEFAULT;
        }

        $config = Cache::get('ventas_configuracion_' . $empresaId)
            ?? Configuracion::where('empresa_id', $empresaId)->first()?->config;
        $minimo = (int) ($config['inventario']['stock_minimo'] ?? 0);

        return $minimo > 0 ? $minimo : self::STOCK_MINIMO_DEFAULT;
    }

    /** `config.inventario.mayoreo_desde` del negocio; null = no usa un mínimo general de mayoreo. */
    public static function mayoreoGeneral(): ?int
    {
        $empresaId = app()->bound('tenant_id') ? app('tenant_id') : null;
        $config = $empresaId ? (Cache::get('ventas_configuracion_' . $empresaId)
            ?? Configuracion::where('empresa_id', $empresaId)->first()?->config) : null;

        return ((int) ($config['inventario']['mayoreo_desde'] ?? 0)) ?: null;
    }

    /** @var array<int, array<string, mixed>> */
    private static array $contexto = [];

    /** Último movimiento de cada producto por nivel de contexto: liga los cambios de datos del mismo guardado. */
    private static array $movimientos = [];

    public static function con(array $contexto, callable $fn): mixed
    {
        self::$contexto[] = $contexto;
        self::$movimientos[] = [];
        try {
            return $fn();
        } finally {
            array_pop(self::$contexto);
            array_pop(self::$movimientos);
        }
    }

    public static function contextoActual(): array
    {
        return self::$contexto ? end(self::$contexto) : [];
    }

    /** Movimiento de existencia que el producto ya tuvo dentro del con() actual, si lo hubo. */
    public static function movimientoDelGuardado(Producto $producto): ?int
    {
        return self::$movimientos ? (end(self::$movimientos)[$producto->id] ?? null) : null;
    }

    /**
     * Lo llama el observer de Producto. $antesMemoria/$despuesMemoria vienen del
     * modelo en memoria; la existencia final se lee de la BD porque increment()
     * sobre una instancia vieja calcula el valor en memoria con datos viejos,
     * pero la BD sí aplica el delta correcto.
     */
    public static function registrarCambio(Producto $producto, int $antesMemoria, int $despuesMemoria, string $tipoDefault): void
    {
        $delta = $despuesMemoria - $antesMemoria;
        if ($delta === 0) {
            return;
        }

        $ctx = self::contextoActual();
        $despues = (int) (Producto::withoutGlobalScopes()->withTrashed()->whereKey($producto->id)->value('stock') ?? $despuesMemoria);

        $movimiento = InventarioMovimiento::create([
            'empresa_id'     => $producto->empresa_id,
            'sucursal_id'    => $producto->sucursal_id,
            'producto_id'    => $producto->id,
            'tipo'           => $ctx['tipo'] ?? $tipoDefault,
            'cantidad'       => $delta,
            'stock_antes'    => $despues - $delta,
            'stock_despues'  => $despues,
            'costo_unitario' => $ctx['costo_unitario'] ?? $producto->precio_compra,
            'referencia'     => $ctx['referencia'] ?? null,
            'nota'           => isset($ctx['nota']) ? mb_substr((string) $ctx['nota'], 0, 500) : null,
            'user_id'        => $ctx['user_id'] ?? auth()->id(),
            'venta_id'       => $ctx['venta_id'] ?? null,
            'entrada_id'     => $ctx['entrada_id'] ?? null,
        ]);
        if (self::$movimientos) {
            self::$movimientos[array_key_last(self::$movimientos)][$producto->id] = $movimiento->id;
        }
        self::avisarMercadoLibre($producto);
        // Una cancelación o devolución no cuenta: es la misma pieza, no mercancía nueva.
        if ($delta > 0 && $despues > 0 && in_array($movimiento->tipo, ['inicial', 'entrada', 'ajuste', 'importacion'], true)) {
            ProductoNegado::cerrarPorLlegada($producto);
        }
    }

    /** Todo cambio de existencia, venga de donde venga, se manda a Mercado Libre en segundo plano. */
    public static function avisarMercadoLibre(Producto $producto): void
    {
        $conectado = MercadoLibreConfig::withoutGlobalScopes()->where('empresa_id', $producto->empresa_id)
            ->where('active', true)->where('auto_sync_stock', true)->exists();
        if ($conectado && MercadoLibreService::publicacionesDe($producto->id)->exists()) {
            SubirExistenciaMercadoLibre::dispatch($producto->empresa_id, $producto->id);
        }
    }

    /**
     * Entrada de mercancía (surtido): suma varias piezas de varios productos en
     * una sola operación y deja un movimiento 'entrada' por producto.
     *
     * @param  array<int, array{producto_id:int, cantidad:int, costo_unitario?:float|null, ligar_proveedor?:bool}>  $items
     *         `ligar_proveedor: false` = no agregar el proveedor de la entrada a ese producto.
     */
    public function registrarEntrada(array $items, ?int $proveedorId, ?string $nota, bool $actualizarCosto, ?int $userId): EntradaMercancia
    {
        return DB::transaction(function () use ($items, $proveedorId, $nota, $actualizarCosto, $userId) {
            // Un producto repetido en la lista se suma en un solo renglón.
            $porProducto = [];
            foreach ($items as $item) {
                $id = (int) $item['producto_id'];
                $porProducto[$id] ??= ['cantidad' => 0, 'costo_unitario' => null, 'ligar' => true];
                $porProducto[$id]['cantidad'] += (int) $item['cantidad'];
                $porProducto[$id]['ligar'] = $porProducto[$id]['ligar'] && ($item['ligar_proveedor'] ?? true);
                if (isset($item['costo_unitario']) && $item['costo_unitario'] !== '' && $item['costo_unitario'] !== null) {
                    $porProducto[$id]['costo_unitario'] = (float) $item['costo_unitario'];
                }
            }

            $entrada = EntradaMercancia::create([
                'proveedor_id' => $proveedorId,
                'user_id'      => $userId,
                'nota'         => $nota,
            ]);

            $piezas = 0;
            $costoTotal = 0.0;

            foreach ($porProducto as $productoId => $dato) {
                $producto = Producto::lockForUpdate()->findOrFail($productoId);
                $producto->rechazarSiEsKit();
                // Sin costo capturado: a cuánto lo vendió ese proveedor la última vez; si no se sabe, el precio de compra.
                $costo = $dato['costo_unitario'] ?? (float) (($proveedorId
                    ? DB::table('producto_proveedor')->where(['producto_id' => $productoId, 'proveedor_id' => $proveedorId])->value('ultimo_costo')
                    : null) ?? $producto->precio_compra);

                // Todo lo que cambia de este producto por la compra queda ligado a su movimiento.
                self::con([
                    'tipo'           => 'entrada',
                    'referencia'     => $entrada->folio,
                    'entrada_id'     => $entrada->id,
                    'costo_unitario' => $costo,
                    'nota'           => $nota,
                    'user_id'        => $userId,
                ], function () use ($producto, $dato, $proveedorId, $actualizarCosto) {
                    $producto->increment('stock', $dato['cantidad']);

                    // Comprarle a un proveedor lo agrega al producto (principal solo si no tenía).
                    if ($proveedorId && $dato['ligar']) {
                        $producto->ligarProveedor($proveedorId, $dato['costo_unitario']);
                        if (!$producto->proveedor_id) {
                            $producto->update(['proveedor_id' => $proveedorId]);
                        }
                    }

                    if ($actualizarCosto && $dato['costo_unitario'] !== null && (float) $producto->precio_compra !== $dato['costo_unitario']) {
                        $producto->update(['precio_compra' => $dato['costo_unitario']]);
                    }
                });

                $piezas += $dato['cantidad'];
                $costoTotal += $dato['cantidad'] * $costo;
            }

            $entrada->update([
                'total_productos' => count($porProducto),
                'total_piezas'    => $piezas,
                'total_costo'     => round($costoTotal, 2),
            ]);

            return $entrada->fresh(['proveedor:id,nombre', 'user:id,name']);
        });
    }
}
