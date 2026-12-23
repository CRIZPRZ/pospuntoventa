<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cómo se contó el efectivo al cerrar: piezas por billete/moneda y lo que se pasó a otra caja. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cajas', function (Blueprint $table) {
            $table->json('conteo')->nullable()->after('efectivo_contado');
        });
    }

    public function down(): void
    {
        Schema::table('cajas', function (Blueprint $table) {
            $table->dropColumn('conteo');
        });
    }
};
