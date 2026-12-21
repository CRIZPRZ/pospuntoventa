<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RepartoDineroItem extends Model
{
    protected $table = 'reparto_dinero_items';

    public $timestamps = false;

    protected $fillable = ['reparto_id', 'apartado_id', 'monto'];

    protected $casts = ['monto' => 'float'];

    public function apartado(): BelongsTo
    {
        return $this->belongsTo(ApartadoDinero::class, 'apartado_id');
    }
}
