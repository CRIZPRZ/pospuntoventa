<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Renglón del kardex. Append-only: nunca se edita ni se borra; lo escribe
 * App\Services\InventarioService desde el observer de Producto.
 */
class InventarioMovimiento extends Model
{
    public const UPDATED_AT = null;

    public const TIPOS = ['inicial', 'venta', 'cancelacion', 'devolucion', 'entrada', 'ajuste', 'importacion', 'mercado_libre'];

    protected $table = 'inventario_movimientos';

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'producto_id', 'tipo', 'cantidad', 'stock_antes', 'stock_despues',
        'costo_unitario', 'referencia', 'nota', 'user_id', 'venta_id', 'entrada_id',
    ];

    protected $casts = [
        'cantidad'       => \App\Casts\CantidadCast::class,
        'stock_antes'    => \App\Casts\CantidadCast::class,
        'stock_despues'  => \App\Casts\CantidadCast::class,
        'costo_unitario' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('inventario_movimientos.empresa_id', app('tenant_id'));
            }
        });
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Otros datos del producto que cambiaron en el mismo guardado (precio, costo…). */
    public function cambios(): HasMany
    {
        return $this->hasMany(ProductoCambio::class, 'movimiento_id');
    }

    public function entrada(): BelongsTo
    {
        return $this->belongsTo(EntradaMercancia::class, 'entrada_id');
    }
}
