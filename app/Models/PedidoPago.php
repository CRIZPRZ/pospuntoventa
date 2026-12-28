<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dinero que el cliente dejó a cuenta de un pedido. En negativo = se le devolvió. */
class PedidoPago extends Model
{
    protected $fillable = ['empresa_id', 'sucursal_id', 'pedido_id', 'monto', 'metodo_pago', 'caja_id', 'fuera_de_caja', 'user_id'];

    protected $casts = ['monto' => 'decimal:2', 'fuera_de_caja' => 'boolean'];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('empresa_id', app('tenant_id'));
            }
        });
    }

    /** Turno al que entró (o del que salió) el efectivo. */
    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
