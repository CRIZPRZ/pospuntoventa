<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Catálogo de marcas de producto (mismo funcionamiento que categorías) y
 * productos.marca_id. Permisos 'ver marcas' / 'gestionar marcas': se dan a los
 * roles admin y a todo rol que ya tenga el permiso equivalente de categorías,
 * para que nadie pierda acceso al catálogo que ya administraba.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marcas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->string('nombre');
            $table->string('descripcion')->nullable();
            $table->string('color', 7)->default('#6366f1');
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->index(['empresa_id', 'nombre']);
        });

        Schema::table('productos', function (Blueprint $table) {
            $table->foreignId('marca_id')->nullable()->after('categoria_id')->constrained('marcas')->nullOnDelete();
        });

        $equivalentes = ['ver marcas' => 'ver categorias', 'gestionar marcas' => 'gestionar categorias'];
        foreach ($equivalentes as $nuevo => $base) {
            $permiso = Permission::firstOrCreate(['name' => $nuevo, 'guard_name' => 'web']);
            $roles = DB::table('roles')->where('name', 'admin')->pluck('id')
                ->merge(
                    DB::table('role_has_permissions')
                        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                        ->where('permissions.name', $base)
                        ->pluck('role_has_permissions.role_id')
                )
                ->unique();
            foreach ($roles as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permiso->id, 'role_id' => $roleId]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marca_id');
        });
        Schema::dropIfExists('marcas');
        Permission::whereIn('name', ['ver marcas', 'gestionar marcas'])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
