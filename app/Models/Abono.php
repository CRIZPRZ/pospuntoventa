<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Abono extends Model
{
    use HasFactory;

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'venta_id', 'cliente_id', 'monto', 'metodo_pago', 'referencia', 'notas', 'caja_id', 'fuera_de_caja', 'user_id',
    ];

    protected $casts = ['monto' => 'decimal:2', 'fuera_de_caja' => 'boolean'];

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
            if (!$model->sucursal_id && app()->bound('sucursal_id')) {
                $model->sucursal_id = app('sucursal_id');
            }
        });
    }

    public function venta()
    {
        return $this->belongsTo(Venta::class);
    }

    /** Turno al que entró el efectivo. */
    public function caja()
    {
        return $this->belongsTo(Caja::class);
    }

    public function cliente()
    {
        return $this->belongsTo(Cliente::class);
    }
}
