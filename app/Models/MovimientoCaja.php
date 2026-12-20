<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dinero que se mueve entre cajas. No se borra: se cancela. */
class MovimientoCaja extends Model
{
    protected $table = 'movimientos_caja';

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'tipo', 'origen_fondo_id', 'origen_caja_id', 'destino_fondo_id', 'destino_caja_id',
        'monto', 'motivo', 'user_id', 'cancelado_at', 'cancelado_por',
    ];

    protected $casts = ['monto' => 'decimal:2', 'cancelado_at' => 'datetime'];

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

    public function origenFondo(): BelongsTo
    {
        return $this->belongsTo(FondoCaja::class, 'origen_fondo_id');
    }

    public function destinoFondo(): BelongsTo
    {
        return $this->belongsTo(FondoCaja::class, 'destino_fondo_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function canceladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelado_por');
    }
}
