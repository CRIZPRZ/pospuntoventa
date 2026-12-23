<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Models\Empresa;

class Venta extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'folio', 'ticket_token', 'user_id', 'caja_id', 'cliente_id',
        'subtotal', 'descuento', 'impuesto', 'total',
        'tipo_pago', 'estado', 'cancelada_por', 'notas',
        'cfdi_uuid', 'cfdi_pac_id', 'cfdi_pac', 'cfdi_xml', 'cfdi_status', 'cfdi_receptor',
        'puntos_ganados', 'puntos_canjeados',
        'capturada_at', 'stock_descontado',
    ];

    protected $casts = [
        'subtotal'         => 'decimal:2',
        'descuento'        => 'decimal:2',
        'impuesto'         => 'decimal:2',
        'total'            => 'decimal:2',
        'cfdi_receptor'    => 'array',
        'puntos_ganados'   => 'integer',
        'puntos_canjeados' => 'integer',
        'capturada_at'     => 'datetime',
        'stock_descontado' => 'boolean',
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
            // Folio único por empresa
            $empresaId = $model->empresa_id;
            $count = static::withoutGlobalScope('tenant')
                ->withTrashed()
                ->where('empresa_id', $empresaId)
                ->count();
            $model->folio = 'V-' . str_pad($count + 1, 6, '0', STR_PAD_LEFT);
            $model->ticket_token = Str::random(48);
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function canceladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelada_por');
    }

    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(VentaItem::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class);
    }

    /** Cobro en la terminal de Mercado Pago con el que se pagó, si lo hubo. */
    public function cobroTerminal(): HasOne
    {
        return $this->hasOne(CobroTerminal::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function abonos(): HasMany
    {
        return $this->hasMany(Abono::class);
    }
}
