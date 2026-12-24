<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Promoción del punto de venta: 3x2 (`nxm`), "2 por $150" (`precio_fijo`), % de descuento
 * o descuento por monto de compra (`compra_minima`).
 * El descuento lo calcula el POS (`utils/promociones.js`), así también funciona sin conexión.
 */
class Promocion extends Model
{
    protected $table = 'promociones';

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'nombre', 'tipo', 'lleva', 'paga', 'precio', 'porcentaje', 'minimo', 'monto',
        'aplica_a', 'ids', 'fecha_inicio', 'fecha_fin', 'activo',
    ];

    protected $casts = [
        'lleva' => 'integer', 'paga' => 'integer', 'precio' => 'float', 'porcentaje' => 'float',
        'minimo' => 'float', 'monto' => 'float',
        'ids' => 'array', 'fecha_inicio' => 'date:Y-m-d', 'fecha_fin' => 'date:Y-m-d', 'activo' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('promociones.empresa_id', app('tenant_id'));
            }
        });

        static::creating(function (self $model) {
            if (! $model->empresa_id && app()->bound('tenant_id')) {
                $model->empresa_id = app('tenant_id');
            }
        });
    }
}
