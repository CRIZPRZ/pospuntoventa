<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Entrega de caja al cambiar de turno: la caja que se cierra guarda a quién se entregó
 * y la que se abre en automático guarda de qué caja viene.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cajas', function (Blueprint $table) {
            $table->foreignId('entregada_a')->nullable()->after('cerrada_por')->constrained('users')->nullOnDelete();
            $table->foreignId('recibida_de_caja_id')->nullable()->after('entregada_a')->constrained('cajas')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cajas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recibida_de_caja_id');
            $table->dropConstrainedForeignId('entregada_a');
        });
    }
};
