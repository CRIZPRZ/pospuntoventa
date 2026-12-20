<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DesktopRelease extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'porcentaje'   => 'integer',
        'tamano'       => 'integer',
        'archivos'     => 'boolean',
        'publicada_at' => 'datetime',
    ];

    public function instalador(): string
    {
        return "EventPOS-Installer-{$this->version}.exe";
    }
}
