<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RepartoDinero extends Model
{
    protected $table = 'repartos_dinero';

    protected $fillable = ['empresa_id', 'sucursal_id', 'desde', 'hasta', 'vendido', 'repartido', 'nota', 'user_id'];

    protected $casts = ['desde' => 'date:Y-m-d', 'hasta' => 'date:Y-m-d', 'vendido' => 'float', 'repartido' => 'float'];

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

    public function items(): HasMany
    {
        return $this->hasMany(RepartoDineroItem::class, 'reparto_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
