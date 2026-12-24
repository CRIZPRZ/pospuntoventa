<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Promoción por monto de compra (`compra_minima`): desde `minimo`, un % (`porcentaje`) o una cantidad fija (`monto`). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promociones', function (Blueprint $table) {
            $table->decimal('minimo', 10, 2)->nullable()->after('porcentaje');
            $table->decimal('monto', 10, 2)->nullable()->after('minimo');
        });
    }

    public function down(): void
    {
        Schema::table('promociones', fn (Blueprint $table) => $table->dropColumn(['minimo', 'monto']));
    }
};
