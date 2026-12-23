<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Caja extends Model
{
    protected $fillable = [
        'empresa_id', 'sucursal_id', 'user_id', 'fondo_inicial', 'total_efectivo', 'total_tarjeta',
        'total_credito', 'total_ventas', 'efectivo_contado', 'conteo', 'diferencia',
        'num_transacciones', 'abierta_at', 'cerrada_at', 'cerrada_por', 'estado', 'observaciones',
        'entregada_a', 'recibida_de_caja_id',
    ];

    protected $casts = [
        'fondo_inicial'    => 'decimal:2',
        'total_efectivo'   => 'decimal:2',
        'total_tarjeta'    => 'decimal:2',
        'total_credito'    => 'decimal:2',
        'total_ventas'     => 'decimal:2',
        'efectivo_contado' => 'decimal:2',
        'conteo'           => 'array',
        'diferencia'       => 'decimal:2',
        'abierta_at'       => 'datetime',
        'cerrada_at'       => 'datetime',
    ];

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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cerradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrada_por');
    }

    /** A quién se entregó al cambiar de turno (null = cierre normal). */
    public function entregadaA(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entregada_a');
    }

    /** Caja del turno anterior de la que se recibió el efectivo. */
    public function recibidaDe(): BelongsTo
    {
        return $this->belongsTo(self::class, 'recibida_de_caja_id');
    }

    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class);
    }
}
