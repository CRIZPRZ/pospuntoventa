<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Nombre de la caja con la que se vende. Hay negocios donde esa misma es su "Caja chica". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sucursales', fn (Blueprint $table) => $table->string('nombre_caja_ventas', 60)->nullable());
    }

    public function down(): void
    {
        Schema::table('sucursales', fn (Blueprint $table) => $table->dropColumn('nombre_caja_ventas'));
    }
};
