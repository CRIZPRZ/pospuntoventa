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
        'tipo_pago', 'estado', 'cancelada_por', 'cancelada_at', 'notas',
        'cfdi_uuid', 'cfdi_pac_id', 'cfdi_pac', 'cfdi_xml', 'cfdi_status', 'cfdi_receptor',
        'puntos_ganados', 'puntos_canjeados',
        'capturada_at', 'stock_descontado', 'devolucion_de_id', 'clave_local',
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
        'cancelada_at'     => 'datetime',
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
                // Ventas (V-) y devoluciones (D-) llevan cada una su consecutivo.
                ->whereNull('devolucion_de_id', 'and', $model->devolucion_de_id !== null)
                ->count();
            $model->folio = ($model->devolucion_de_id ? 'D-' : 'V-') . str_pad($count + 1, 6, '0', STR_PAD_LEFT);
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

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /** Pedido que se entregó con esta venta (ver PedidoEntregaService). */
    public function pedido(): HasOne
    {
        return $this->hasOne(Pedido::class);
    }

    /** Método con mayor monto: el SAT pide uno solo. La venta de un pedido se pagó con lo que se cobró en él. */
    public function metodoPrincipal(): string
    {
        [$pagos, $columna] = match ($this->tipo_pago) {
            'mixto'    => [$this->pagos(), 'metodo'],
            'anticipo' => [$this->pedido?->pagos(), 'metodo_pago'],
            default    => [null, null],
        };

        return $columna ? ($pagos?->selectRaw("{$columna} as m, SUM(monto) as total")->groupBy($columna)->orderByDesc('total')->value('m') ?? 'efectivo') : $this->tipo_pago;
    }

    /** Devoluciones de esta venta (ventas en negativo). */
    public function devoluciones(): HasMany
    {
        return $this->hasMany(Venta::class, 'devolucion_de_id');
    }

    /** Venta original, si esta es una devolución. */
    public function devolucionDe(): BelongsTo
    {
        return $this->belongsTo(Venta::class, 'devolucion_de_id');
    }

    public function abonos(): HasMany
    {
        return $this->hasMany(Abono::class);
    }
}
