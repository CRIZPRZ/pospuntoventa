<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Qué dato de un producto cambió, de cuánto a cuánto y quién. Append-only; lo escribe HistorialProductoService. */
class ProductoCambio extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'producto_cambios';

    protected $fillable = ['empresa_id', 'producto_id', 'movimiento_id', 'user_id', 'origen', 'cambios'];

    protected $casts = ['cambios' => 'array'];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('producto_cambios.empresa_id', app('tenant_id'));
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
