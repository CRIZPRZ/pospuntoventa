<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductoMeli extends Model
{
    protected $table = 'producto_meli';

    protected $fillable = [
        'empresa_id', 'producto_id', 'meli_item_id', 'status', 'listing_type_id',
        'price_usd', 'last_sync_at', 'published_at',
    ];

    protected $casts = [
        'price_usd' => 'decimal:2',
        'last_sync_at' => 'datetime',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $q) {
            if (app()->bound('tenant_id')) {
                $q->where('producto_meli.empresa_id', app('tenant_id'));
            }
        });
        static::creating(fn (self $m) => $m->empresa_id ??= app()->bound('tenant_id') ? app('tenant_id') : null);
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    public function kits(): HasMany
    {
        return $this->hasMany(ProductoMeliKit::class);
    }

    public function esKit(): bool
    {
        return $this->kits()->exists();
    }

    public function stockDisponible(): int
    {
        if ($this->esKit()) {
            // Una pieza eliminada deja el kit en 0: ya no se puede armar.
            return max(0, (int) $this->kits()->with('producto')->get()
                ->map(fn ($k) => intdiv((int) ($k->producto?->stock ?? 0), max(1, $k->cantidad)))->min());
        }

        return max(0, $this->producto?->stock ?? 0);
    }
}
