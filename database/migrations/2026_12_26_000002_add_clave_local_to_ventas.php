<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Clave que pone el POS a cada cobro: si lo manda otra vez (se cortó el internet), no se registra doble. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->string('clave_local', 64)->nullable();
            $table->unique(['empresa_id', 'clave_local']);
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropUnique(['empresa_id', 'clave_local']);
            $table->dropColumn('clave_local');
        });
    }
};
