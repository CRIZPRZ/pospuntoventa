<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Caja que crea el negocio, además de la principal. `activo` false = eliminada, con historial. El saldo no se guarda: sale de sus movimientos (CajaDineroService). */
class FondoCaja extends Model
{
    protected $table = 'fondos_caja';

    protected $fillable = ['empresa_id', 'sucursal_id', 'nombre', 'solo_admin', 'activo'];

    protected $casts = ['solo_admin' => 'boolean', 'activo' => 'boolean'];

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
}
