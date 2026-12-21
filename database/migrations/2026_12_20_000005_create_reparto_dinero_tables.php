<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Reparto de lo vendido: apartados (deudas, gastos fijos, ahorro) y cada reparto
 * confirmado con cuánto le tocó a cada uno. Solo registro: no mueve dinero de caja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('apartados_dinero', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('nombre', 60);
            $table->string('descripcion')->nullable();
            $table->string('tipo', 10);             // deuda | gasto | ahorro
            $table->string('regla', 12);            // porcentaje | fijo
            $table->decimal('valor', 12, 2);        // % o monto por reparto
            $table->decimal('meta', 12, 2)->nullable(); // deuda: total a pagar
            $table->unsignedSmallInteger('prioridad')->default(1);
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->index(['empresa_id', 'prioridad']);
        });

        Schema::create('repartos_dinero', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->date('desde');
            $table->date('hasta');
            $table->decimal('vendido', 12, 2);
            $table->decimal('repartido', 12, 2);
            $table->string('nota')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['empresa_id', 'sucursal_id', 'desde']);
        });

        Schema::create('reparto_dinero_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reparto_id')->constrained('repartos_dinero')->cascadeOnDelete();
            $table->foreignId('apartado_id')->constrained('apartados_dinero')->cascadeOnDelete();
            $table->decimal('monto', 12, 2);
            $table->index('apartado_id');
        });

        foreach (['ver reparto', 'gestionar reparto'] as $nombre) {
            $permiso = Permission::firstOrCreate(['name' => $nombre, 'guard_name' => 'web']);
            foreach (DB::table('roles')->where('name', 'admin')->pluck('id') as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permiso->id, 'role_id' => $roleId]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('reparto_dinero_items');
        Schema::dropIfExists('repartos_dinero');
        Schema::dropIfExists('apartados_dinero');
        Permission::whereIn('name', ['ver reparto', 'gestionar reparto'])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
