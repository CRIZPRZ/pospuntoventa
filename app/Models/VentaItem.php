<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VentaItem extends Model
{
    protected $fillable = [
        'venta_id', 'origen_item_id', 'producto_id', 'nombre_producto',
        'precio_unitario', 'costo_unitario', 'cantidad', 'unidad', 'descuento', 'subtotal',
        'promocion_id', 'promocion', 'componentes',
    ];

    protected $casts = [
        'cantidad' => \App\Casts\CantidadCast::class . ':5',
        'precio_unitario' => 'decimal:2',
        'costo_unitario' => 'decimal:2',
        'descuento' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'componentes' => 'array',
    ];

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    /** Lo que llevaba cada kit de esta partida: ["1 x Labial", …]; vacío si no es un kit. */
    public function contenidoKit(): array
    {
        return array_map(fn ($c) => "{$c['cantidad']} x {$c['nombre']}", $this->componentes ?? []);
    }

    /** "2" o "1.25 kg". */
    public function cantidadTexto(): string
    {
        return \App\Support\Cantidad::texto($this->cantidad, $this->unidad);
    }

    /** Partidas de devolución de esta partida (cantidades negativas). */
    public function devueltos(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(VentaItem::class, 'origen_item_id');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
