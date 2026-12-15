<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Da TODOS los permisos existentes a cada rol 'admin'. Los admins de empresas
 * registradas antes de que existiera un permiso (p. ej. 'ver dashboard',
 * 'ver inventario') no lo tenían y en Roles aparecían con 0/N. El acceso real
 * ya lo cubre Gate::before; esto deja los datos (y la pantalla de Roles) correctos.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permisos = DB::table('permissions')->where('guard_name', 'web')->pluck('id');
        $admins = DB::table('roles')->where('name', 'admin')->pluck('id');

        foreach ($admins as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(
                $permisos->map(fn ($p) => ['permission_id' => $p, 'role_id' => $roleId])->all()
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // No se quitan permisos: no se sabe cuáles tenía cada admin antes.
    }
};
