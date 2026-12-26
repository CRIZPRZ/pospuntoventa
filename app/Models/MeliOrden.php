<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Venta hecha en Mercado Libre. `items.*.piezas` dice exactamente qué se descontó, para regresar lo mismo si se cancela. */
class MeliOrden extends Model
{
    protected $table = 'meli_ordenes';

    protected $fillable = [
        'empresa_id', 'meli_order_id', 'pack_id', 'status', 'fecha', 'total', 'comision', 'comprador',
        'items', 'descontada_at', 'regresada_at', 'aviso',
    ];

    protected $casts = [
        'items' => 'array', 'fecha' => 'datetime', 'descontada_at' => 'datetime', 'regresada_at' => 'datetime',
        'total' => 'float', 'comision' => 'float',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $q) {
            if (app()->bound('tenant_id')) {
                $q->where('meli_ordenes.empresa_id', app('tenant_id'));
            }
        });
        static::creating(fn (self $m) => $m->empresa_id ??= app()->bound('tenant_id') ? app('tenant_id') : null);
    }
}
