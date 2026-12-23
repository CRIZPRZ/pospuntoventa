<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Copia de un corte que se ve con un enlace público, sin sesión y solo lectura. El token es la llave. */
class CorteCompartido extends Model
{
    public const DIAS_VIGENCIA = 30;

    protected $table = 'cortes_compartidos';

    protected $fillable = ['empresa_id', 'user_id', 'token', 'tipo', 'datos', 'expira_at'];

    protected $casts = ['datos' => 'array', 'expira_at' => 'datetime'];
}
