<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kits: un producto que se arma con piezas de otros. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->boolean('es_kit')->default(false);
        });

        Schema::create('producto_kit', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kit_id')->constrained('productos')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->unsignedInteger('cantidad');
            $table->unique(['kit_id', 'producto_id']);
        });

        Schema::table('venta_items', function (Blueprint $table) {
            // Qué llevaba el kit al venderse: [{producto_id, nombre, cantidad (por kit), costo}].
            $table->json('componentes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('venta_items', fn (Blueprint $table) => $table->dropColumn('componentes'));
        Schema::dropIfExists('producto_kit');
        Schema::table('productos', fn (Blueprint $table) => $table->dropColumn('es_kit'));
    }
};
