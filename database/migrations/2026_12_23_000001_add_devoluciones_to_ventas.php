<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Una devolución es una venta en negativo ligada a la original (ver DevolucionService). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->foreignId('devolucion_de_id')->nullable()->constrained('ventas')->nullOnDelete();
        });
        Schema::table('venta_items', function (Blueprint $table) {
            // Partida original que se devuelve (solo en devoluciones).
            $table->foreignId('origen_item_id')->nullable()->constrained('venta_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('venta_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('origen_item_id'));
        Schema::table('ventas', fn (Blueprint $table) => $table->dropConstrainedForeignId('devolucion_de_id'));
    }
};
