<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Producto que pidieron y no había. Un renglón por producto mientras esté pendiente (ver ComprasService). */
class ProductoNegado extends Model
{
    protected $table = 'productos_negados';

    protected $fillable = ['empresa_id', 'sucursal_id', 'producto_id', 'nombre', 'piezas', 'veces', 'user_id', 'cerrado_at', 'lista_at'];

    protected $casts = ['piezas' => 'integer', 'veces' => 'integer', 'cerrado_at' => 'datetime', 'lista_at' => 'datetime'];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('productos_negados.empresa_id', app('tenant_id'));
            }
        });

        static::creating(function (self $model) {
            if (! $model->empresa_id && app()->bound('tenant_id')) {
                $model->empresa_id = app('tenant_id');
            }
            if (! $model->sucursal_id && app()->bound('sucursal_id')) {
                $model->sucursal_id = app('sucursal_id');
            }
        });
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    public function scopePendientes(Builder $q): Builder
    {
        return $q->whereNull('cerrado_at');
    }

    /** Llegó mercancía de este producto: deja de estar negado. También si se había anotado solo con su nombre. */
    public static function cerrarPorLlegada(Producto $producto): void
    {
        static::withoutGlobalScope('tenant')->pendientes()
            ->where('empresa_id', $producto->empresa_id)->where('sucursal_id', $producto->sucursal_id)
            ->where(fn ($q) => $q->where('producto_id', $producto->id)
                ->orWhere(fn ($n) => $n->whereNull('producto_id')->whereRaw('LOWER(nombre) = ?', [mb_strtolower(trim($producto->nombre))])))
            ->update(['cerrado_at' => now()]);
    }
}
