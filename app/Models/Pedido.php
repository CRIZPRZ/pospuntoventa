<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pedido extends Model
{
    use SoftDeletes;

    /** Estados en orden => texto. */
    public const ESTADOS = [
        'pendiente' => 'Pendiente', 'confirmado' => 'Confirmado', 'en_proceso' => 'En proceso', 'listo' => 'Listo',
        'enviado' => 'Enviado', 'entregado' => 'Entregado', 'cancelado' => 'Cancelado',
    ];

    protected $fillable = [
        'empresa_id', 'sucursal_id', 'folio', 'ticket_token', 'cotizacion_id', 'cliente_id', 'nombre_cliente',
        'email_cliente', 'telefono_cliente', 'vendedor_id', 'fecha', 'fecha_entrega', 'status',
        'subtotal', 'descuento', 'impuesto_pct', 'total', 'notas', 'venta_id',
    ];

    protected $casts = [
        'fecha'         => 'date',
        'fecha_entrega' => 'date',
        'subtotal'      => 'decimal:2',
        'descuento'     => 'decimal:2',
        'impuesto_pct'  => 'decimal:2',
        'total'         => 'decimal:2',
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
            if (!$model->sucursal_id && app()->bound('sucursal_id')) {
                $model->sucursal_id = app('sucursal_id');
            }
            if (!$model->folio) {
                $model->folio = static::generarFolio($model->empresa_id);
            }
            $model->ticket_token = Str::random(48);
        });
    }

    public static function generarFolio(?int $empresaId = null): string
    {
        $id = $empresaId ?? (app()->bound('tenant_id') ? app('tenant_id') : null);

        $ultimo = static::withoutGlobalScope('tenant')
            ->withTrashed()
            ->where('empresa_id', $id)
            ->where('folio', 'like', 'PED-%')
            ->orderByDesc('id')
            ->value('folio');

        $siguiente = 1;
        if ($ultimo) {
            $numero = (int) str_replace('PED-', '', $ultimo);
            $siguiente = $numero + 1;
        }

        return 'PED-' . str_pad($siguiente, 4, '0', STR_PAD_LEFT);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function cotizacion(): BelongsTo
    {
        return $this->belongsTo(Cotizacion::class);
    }

    /** Venta que se registró al entregarlo. */
    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vendedor_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PedidoItem::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PedidoPago::class);
    }

    /** Lo que el cliente lleva pagado (anticipos menos devoluciones). */
    public function montoPagado(): float
    {
        return round((float) $this->pagos()->sum('monto'), 2);
    }

    /** `subtotal` ya trae restado el descuento general: el importe del descuento sale de los renglones. */
    public function desglose(): array
    {
        $bruto = round((float) $this->items->sum('subtotal'), 2);
        $descuento = round($bruto * (float) $this->descuento / 100, 2);

        return ['bruto' => $bruto, 'descuento' => $descuento, 'impuesto' => round((float) $this->total - $bruto + $descuento, 2)];
    }

    /** Renglones "Anticipo / Resta" para el correo, el WhatsApp y el PDF. Vacío si no ha dejado nada. */
    public function renglonesPago(): array
    {
        $pagado = $this->montoPagado();
        $resta = round((float) $this->total - $pagado, 2);

        return $pagado > 0 ? ($resta > 0 ? ['Anticipo' => $pagado, 'Resta' => $resta] : ['Pagado' => $pagado]) : [];
    }
}
