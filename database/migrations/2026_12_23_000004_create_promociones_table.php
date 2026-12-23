<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Promociones del punto de venta y con cuál se vendió cada partida. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promociones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->string('nombre', 60);
            $table->string('tipo', 15);                            // nxm | precio_fijo | porcentaje
            $table->unsignedSmallInteger('lleva')->nullable();     // piezas del grupo (nxm, precio_fijo)
            $table->unsignedSmallInteger('paga')->nullable();      // nxm
            $table->decimal('precio', 10, 2)->nullable();          // precio_fijo: por todo el grupo
            $table->decimal('porcentaje', 5, 2)->nullable();
            $table->string('aplica_a', 12);                        // todo | productos | categorias | marcas
            $table->json('ids')->nullable();
            $table->date('fecha_inicio');
            $table->date('fecha_fin')->nullable();                 // null = sin fecha de término
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->index(['empresa_id', 'activo']);
        });

        Schema::table('venta_items', function (Blueprint $table) {
            $table->foreignId('promocion_id')->nullable()->constrained('promociones')->nullOnDelete();
            $table->string('promocion', 60)->nullable();           // nombre al vender: sigue si se borra la promoción
        });

        // Administrarlas: admin y quien ya maneja productos y precios. Cobrar con ellas no pide permiso.
        $permiso = Permission::firstOrCreate(['name' => 'gestionar promociones', 'guard_name' => 'web']);
        $roles = DB::table('roles')->where('name', 'admin')->pluck('id')->merge(
            DB::table('role_has_permissions')->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('permissions.name', 'gestionar productos')->pluck('role_has_permissions.role_id')
        )->unique();
        foreach ($roles as $rol) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permiso->id, 'role_id' => $rol]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('venta_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('promocion_id');
            $table->dropColumn('promocion');
        });
        Schema::dropIfExists('promociones');
        Permission::where('name', 'gestionar promociones')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
