<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un producto tocado por una importación: cómo estaba (`antes`, null si se creó) y cómo quedó (`despues`). */
class ImportacionProductoItem extends Model
{
    public $timestamps = false;

    protected $table = 'importacion_producto_items';

    protected $fillable = ['importacion_id', 'producto_id', 'accion', 'antes', 'despues', 'stock_delta', 'movimiento_id'];

    protected $casts = ['antes' => 'array', 'despues' => 'array', 'stock_delta' => \App\Casts\CantidadCast::class, 'movimiento_id' => 'integer'];
}
