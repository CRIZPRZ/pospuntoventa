<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Compra pedida a un proveedor. No mueve existencias hasta que se recibe (ver ComprasService). */
class PedidoProveedor extends Model
{
    protected $table = 'pedidos_proveedor';

    protected $fillable = ['empresa_id', 'sucursal_id', 'folio', 'proveedor_id', 'user_id', 'estado', 'items', 'entrada_id'];

    protected $casts = ['items' => 'array'];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('pedidos_proveedor.empresa_id', app('tenant_id'));
            }
        });

        static::creating(function (self $model) {
            if (! $model->empresa_id && app()->bound('tenant_id')) {
                $model->empresa_id = app('tenant_id');
            }
            if (! $model->sucursal_id && app()->bound('sucursal_id')) {
                $model->sucursal_id = app('sucursal_id');
            }
            // Los pedidos se cancelan, no se borran: contar da el consecutivo. El unique evita duplicados.
            $n = static::withoutGlobalScopes()->where('empresa_id', $model->empresa_id)->count() + 1;
            $model->folio ??= 'C-' . str_pad((string) $n, 6, '0', STR_PAD_LEFT);
        });
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function entrada(): BelongsTo
    {
        return $this->belongsTo(EntradaMercancia::class, 'entrada_id');
    }
}
