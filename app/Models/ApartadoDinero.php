<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Concepto al que se le reparte lo vendido: deuda (con meta), gasto fijo o ahorro. */
class ApartadoDinero extends Model
{
    protected $table = 'apartados_dinero';

    protected $fillable = ['empresa_id', 'nombre', 'descripcion', 'tipo', 'regla', 'valor', 'frecuencia', 'meta', 'prioridad', 'activo'];

    protected $casts = ['valor' => 'float', 'meta' => 'float', 'prioridad' => 'integer', 'activo' => 'boolean'];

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
        });
    }

    /** Cada cuánto se paga un monto fijo. `reparto` = el monto completo en cada reparto. */
    public const FRECUENCIAS = ['reparto', 'semanal', 'mensual', 'bimestral'];

    public function items(): HasMany
    {
        return $this->hasMany(RepartoDineroItem::class, 'apartado_id');
    }
}
