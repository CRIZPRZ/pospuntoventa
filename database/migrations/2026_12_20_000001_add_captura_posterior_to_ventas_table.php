<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ventas de días anteriores pasadas de la libreta al sistema:
 * `created_at` lleva el día en que se vendió y estas columnas dicen que se capturó después
 * y si descontó inventario (al cancelar solo se regresa lo que sí se descontó).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->timestamp('capturada_at')->nullable();
            $table->boolean('stock_descontado')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropColumn(['capturada_at', 'stock_descontado']);
        });
    }
};
