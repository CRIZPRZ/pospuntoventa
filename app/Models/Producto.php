<?php

namespace App\Models;

use App\Casts\CantidadCast;
use App\Support\Cantidad;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class Producto extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'categoria_id', 'marca_id', 'proveedor_id', 'nombre', 'descripcion', 'codigo',
        'codigo_barras', 'precio', 'precio_mayoreo', 'mayoreo_desde', 'precio_compra', 'stock', 'stock_minimo', 'unidad',
        'imagen', 'imagenes', 'activo', 'disponible_ml', 'control_stock',
        'puntos_por_unidad', 'atributos', 'es_kit',
    ];

    /** Piezas desde las que se cobra mayoreo (propio o general del negocio); null = no aplica. */
    public function mayoreoMinimo(?int $general): ?int
    {
        $mayoreo = (float) $this->precio_mayoreo;

        // El mínimo general se piensa en piezas: a granel solo cuenta el del producto.
        $desde = $this->mayoreo_desde ?: (Cantidad::esGranel($this->unidad) ? null : $general);

        return $mayoreo > 0 && $mayoreo < (float) $this->precio ? $desde : null;
    }

    protected $casts = [
        'precio'            => 'decimal:2',
        'precio_compra'     => 'decimal:2',
        'stock'             => CantidadCast::class,
        'stock_minimo'      => CantidadCast::class,
        'activo'            => 'boolean',
        'control_stock'     => 'boolean',
        'es_kit'            => 'boolean',
        'puntos_por_unidad' => 'integer',
        'mayoreo_desde'     => 'integer',
        // Campos personalizados del negocio: {id de campos_producto: valor}.
        'atributos'         => 'array',
    ];

    /** Mínimo propio; si está vacío o en 0, el general del negocio (`InventarioService::stockMinimoGeneral()`). */
    public function stockMinimoEfectivo(int $general): int|float
    {
        return $this->stock_minimo > 0 ? $this->stock_minimo : $general;
    }

    /** Queda algo, pero menos del mínimo (agotado va aparte). Misma regla que `src/utils/stock.js` del frontend. */
    public function esStockBajo(int $general): bool
    {
        return $this->stock > 0 && $this->stock < $this->stockMinimoEfectivo($general);
    }

    /** `esStockBajo()` en SQL. */
    public function scopeStockBajo(Builder $query, int $general): Builder
    {
        return $query->where('stock', '>', 0)->whereRaw('stock < COALESCE(NULLIF(stock_minimo, 0), ?)', [$general]);
    }

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('empresa_id', app('tenant_id'));
            }
        });

        static::creating(function (self $model) {
            if (!$model->empresa_id && app()->bound('tenant_id')) {
                $model->empresa_id = app('tenant_id');
            }
            if (!$model->sucursal_id && app()->bound('sucursal_id')) {
                $model->sucursal_id = app('sucursal_id');
            }
        });

        // Un kit no tiene existencias, costo ni proveedor propios (ver KitService), venga de donde venga el cambio.
        static::saving(function (self $model) {
            if ($model->es_kit) {
                $model->forceFill(['stock' => 0, 'control_stock' => false, 'precio_compra' => 0, 'proveedor_id' => null, 'unidad' => 'pieza']);
            }
            // Las fracciones solo existen a granel (kg, litro, metro).
            $granel = Cantidad::esGranel($model->unidad);
            if ($model->isDirty(['stock', 'unidad']) && is_float($model->stock) && ! $granel) {
                abort(422, "{$model->nombre} se vende por pieza: la existencia ({$model->stock}) debe ser un número entero.");
            }
            if ($granel && $model->exists && $model->isDirty('unidad') && $model->enKits()->exists()) {
                abort(422, "{$model->nombre} está en un kit y los kits solo llevan piezas. Quítalo del kit para venderlo a granel.");
            }
        });

        // Kardex: todo cambio de stock queda en inventario_movimientos.
        // El contexto (venta, entrada, importación…) lo da InventarioService::con().
        static::created(function (self $model) {
            \App\Services\InventarioService::registrarCambio($model, 0, $model->stock ?? 0, 'inicial');
        });
        static::updated(function (self $model) {
            if ($model->wasChanged('stock')) {
                \App\Services\InventarioService::registrarCambio($model, $model->getOriginal('stock') ?? 0, $model->stock ?? 0, 'ajuste');
            }
            // Los demás datos (precio, nombre, categoría…) van al historial de cambios del producto.
            \App\Services\HistorialProductoService::registrarEdicion($model);
        });
        static::deleted(fn (self $model) => \App\Services\HistorialProductoService::registrar(
            $model, [['campo' => 'Producto', 'antes' => null, 'despues' => 'Eliminado']]
        ));

        // El proveedor principal siempre está en producto_proveedor, venga de donde venga el cambio
        // (formulario, importación, ticket…). El anterior se conserva como adicional.
        static::created(fn (self $model) => $model->reflejarProveedorPrincipal());
        static::updated(function (self $model) {
            if ($model->wasChanged(['proveedor_id', 'precio_compra'])) {
                $model->reflejarProveedorPrincipal();
            }
        });
    }

    public function getImagenAttribute(?string $value): ?string
    {
        if (!$value) return null;
        return $this->toFullUrl($value);
    }

    public function setImagenAttribute(?string $value): void
    {
        $this->attributes['imagen'] = $value ? $this->toRelativePath($value) : null;
    }

    public function getImagenesAttribute(mixed $value): array
    {
        $paths = is_array($value) ? $value : (json_decode($value ?? '[]', true) ?? []);
        return array_values(array_map(fn($p) => $this->toFullUrl($p), array_filter($paths)));
    }

    public function setImagenesAttribute(mixed $value): void
    {
        $paths = array_values(array_filter(array_map(
            fn($p) => $p ? $this->toRelativePath($p) : null,
            (array) $value
        )));
        $this->attributes['imagenes'] = json_encode($paths);
    }

    private function toFullUrl(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }
        // Strip any accidental /storage/ prefix before generating URL
        $clean = ltrim(preg_replace('#^/storage/#', '', $path), '/');
        // Always use 'public' disk — images are stored with store('...', 'public')
        $url = Storage::disk('public')->url($clean);
        // Fallback: if still relative, prefix with APP_URL manually
        if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
            $base = rtrim(config('app.url'), '/');
            $url = $base . '/' . ltrim($url, '/');
        }
        return $url;
    }

    private function toRelativePath(string $url): string
    {
        if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
            return $url;
        }
        $path = parse_url($url, PHP_URL_PATH) ?? $url;
        return ltrim(preg_replace('#^/storage/#', '', $path), '/');
    }

    public function getCostoAttribute()
    {
        return $this->precio_compra;
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    public function marca(): BelongsTo
    {
        return $this->belongsTo(Marca::class);
    }

    /** Proveedor principal (cortes, lista de surtido). */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    /** Todos sus proveedores, incluido el principal; `pivot.ultimo_costo` = a cuánto lo vendió cada uno. */
    public function proveedores(): BelongsToMany
    {
        return $this->belongsToMany(Proveedor::class, 'producto_proveedor')->withPivot('ultimo_costo')->withTimestamps();
    }

    /**
     * Reemplaza la lista de proveedores. Si el principal no está en la lista, lo es el primero.
     *
     * @param  array<int, float|null>  $costos  [proveedor_id => último costo]
     */
    public function guardarProveedores(?int $principalId, array $costos): void
    {
        $principalId = $principalId && array_key_exists($principalId, $costos) ? $principalId : array_key_first($costos);

        if ((int) $this->proveedor_id !== (int) $principalId) {
            $this->update(['proveedor_id' => $principalId]);
        }
        $antes = $this->proveedores()->pluck('proveedores.nombre', 'proveedores.id')->sort();
        $this->proveedores()->sync(array_map(fn ($costo) => ['ultimo_costo' => $costo], $costos));
        // Con un solo proveedor ya quedó anotado como cambio del principal.
        $despues = $this->proveedores()->pluck('proveedores.nombre', 'proveedores.id')->sort();
        if ($antes->all() !== $despues->all() && max($antes->count(), $despues->count()) > 1) {
            \App\Services\HistorialProductoService::registrar($this, [[
                'campo' => 'Proveedores', 'antes' => $antes->implode(', ') ?: null, 'despues' => $despues->implode(', ') ?: null,
            ]]);
        }
        $this->reflejarProveedorPrincipal();
    }

    /** Liga un proveedor (sin quitar los demás) y, si se conoce, actualiza su último costo. */
    public function ligarProveedor(int $proveedorId, ?float $costo = null): void
    {
        DB::table('producto_proveedor')->insertOrIgnore([
            'producto_id' => $this->id, 'proveedor_id' => $proveedorId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($costo !== null) {
            DB::table('producto_proveedor')->where(['producto_id' => $this->id, 'proveedor_id' => $proveedorId])
                ->update(['ultimo_costo' => $costo, 'updated_at' => now()]);
        }
    }

    /** Asegura la liga del principal. Con un solo proveedor, su costo ES el precio de compra del producto. */
    private function reflejarProveedorPrincipal(): void
    {
        if (!$this->proveedor_id) {
            return;
        }
        $this->ligarProveedor((int) $this->proveedor_id);
        if ((float) $this->precio_compra > 0 && DB::table('producto_proveedor')->where('producto_id', $this->id)->count() === 1) {
            $this->ligarProveedor((int) $this->proveedor_id, (float) $this->precio_compra);
        }
    }

    /** Lo que lleva un kit, con `pivot.cantidad`. Incluye eliminados: con uno faltante el kit ya no se puede armar. */
    public function piezasKit(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'producto_kit', 'kit_id', 'producto_id')->withPivot('cantidad')->withTrashed();
    }

    /** Kits que llevan este producto. */
    public function enKits(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'producto_kit', 'producto_id', 'kit_id');
    }

    /** Un kit no se surte ni se ajusta: eso se hace con sus piezas. */
    public function rechazarSiEsKit(): void
    {
        abort_if((bool) $this->es_kit, 422, "{$this->nombre} es un kit: sus existencias salen de los productos que lleva.");
    }

    public function movimientosInventario(): HasMany
    {
        return $this->hasMany(InventarioMovimiento::class);
    }

    public function ventaItems(): HasMany
    {
        return $this->hasMany(VentaItem::class);
    }

    public function mercadoLibre(): HasMany
    {
        return $this->hasMany(ProductoMeli::class);
    }
}
