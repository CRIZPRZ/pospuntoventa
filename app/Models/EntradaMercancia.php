<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Surtido en lote: un solo registro por entrega de mercancía; sus renglones
 * son los movimientos de kardex con entrada_id.
 */
class EntradaMercancia extends Model
{
    protected $table = 'entradas_mercancia';

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'folio', 'proveedor_id', 'user_id', 'nota',
        'total_productos', 'total_piezas', 'total_costo',
    ];

    protected $casts = [
        'total_productos' => 'integer',
        'total_piezas'    => \App\Casts\CantidadCast::class,
        'total_costo'     => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('entradas_mercancia.empresa_id', app('tenant_id'));
            }
        });

        static::creating(function (self $model) {
            if (!$model->empresa_id && app()->bound('tenant_id')) {
                $model->empresa_id = app('tenant_id');
            }
            if (!$model->sucursal_id && app()->bound('sucursal_id')) {
                $model->sucursal_id = app('sucursal_id');
            }
            if (!$model->folio) {
                // Consecutivo por empresa; el unique (empresa_id, folio) evita duplicados.
                $n = static::withoutGlobalScopes()->where('empresa_id', $model->empresa_id)->count() + 1;
                $model->folio = 'E-' . str_pad((string) max($n, 1), 6, '0', STR_PAD_LEFT);
            }
        });
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(InventarioMovimiento::class, 'entrada_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
