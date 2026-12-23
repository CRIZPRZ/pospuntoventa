<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** De qué caja (turno) salió el pago a proveedor en efectivo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos_proveedores', function (Blueprint $table) {
            $table->foreignId('caja_id')->nullable()->constrained('cajas')->nullOnDelete();
            // Efectivo que no era de la caja (p. ej. del bolsillo del dueño): el corte no lo resta.
            $table->boolean('fuera_de_caja')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('pagos_proveedores', function (Blueprint $table) {
            $table->dropConstrainedForeignId('caja_id');
            $table->dropColumn('fuera_de_caja');
        });
    }
};
