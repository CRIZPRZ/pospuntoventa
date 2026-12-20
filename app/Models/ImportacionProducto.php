<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Una carga de Excel de productos. La escribe y revierte App\Services\ImportacionProductosService. */
class ImportacionProducto extends Model
{
    protected $table = 'importaciones_productos';

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'user_id', 'archivo', 'creados', 'actualizados', 'con_error',
        'catalogos', 'resultado', 'revertida_at', 'revertida_por',
    ];

    protected $casts = ['catalogos' => 'array', 'resultado' => 'array', 'revertida_at' => 'datetime'];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('importaciones_productos.empresa_id', app('tenant_id'));
            }
        });
        static::creating(function (self $model) {
            if (!$model->empresa_id && app()->bound('tenant_id')) {
                $model->empresa_id = app('tenant_id');
            }
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(ImportacionProductoItem::class, 'importacion_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
