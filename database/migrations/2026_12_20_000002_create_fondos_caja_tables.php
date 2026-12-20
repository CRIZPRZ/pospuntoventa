<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caja chica, caja grande y las que cree el negocio ("fondos"), aparte de la caja de
 * ventas (tabla `cajas`, un registro por turno). Opcional por sucursal: `usa_fondos`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sucursales', function (Blueprint $table) {
            $table->boolean('usa_fondos')->default(false);
        });

        Schema::create('fondos_caja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->constrained('sucursales')->cascadeOnDelete();
            $table->string('nombre', 60);
            $table->boolean('solo_admin')->default(false); // solo el admin ve el saldo y saca dinero
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        // origen null = dinero que entra de fuera; destino null = gasto.
        Schema::create('movimientos_caja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->constrained('sucursales')->cascadeOnDelete();
            $table->string('tipo', 20); // inicial | entrada | gasto | traspaso
            $table->foreignId('origen_fondo_id')->nullable()->constrained('fondos_caja')->cascadeOnDelete();
            $table->foreignId('origen_caja_id')->nullable()->constrained('cajas')->cascadeOnDelete();
            $table->foreignId('destino_fondo_id')->nullable()->constrained('fondos_caja')->cascadeOnDelete();
            $table->foreignId('destino_caja_id')->nullable()->constrained('cajas')->cascadeOnDelete();
            $table->decimal('monto', 12, 2);
            $table->string('motivo', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelado_at')->nullable();
            $table->foreignId('cancelado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['sucursal_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_caja');
        Schema::dropIfExists('fondos_caja');
        Schema::table('sucursales', fn (Blueprint $table) => $table->dropColumn('usa_fondos'));
    }
};
