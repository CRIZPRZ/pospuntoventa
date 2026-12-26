<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A qué caja (turno) entró el abono en efectivo y quién lo recibió. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('abonos', function (Blueprint $table) {
            $table->foreignId('caja_id')->nullable()->constrained('cajas')->nullOnDelete();
            // Efectivo que no entró a la caja (p. ej. lo guardó el dueño): el corte no lo suma.
            $table->boolean('fuera_de_caja')->default(false);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('abonos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('caja_id');
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn('fuera_de_caja');
        });
    }
};
