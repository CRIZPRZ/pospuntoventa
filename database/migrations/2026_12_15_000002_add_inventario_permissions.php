<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos del kardex:
 *  - 'ver inventario'       → consultar movimientos (kardex) y entradas.
 *  - 'registrar entradas'   → surtir mercancía en lote. Separado de
 *    'gestionar productos' para poder dárselo a un empleado que recibe
 *    mercancía sin dejarlo editar precios/productos.
 * Los roles 'admin' existentes (uno por empresa) los reciben; los demás roles
 * los asigna el dueño desde Roles.
 */
return new class extends Migration
{
    private const PERMISOS = ['ver inventario', 'registrar entradas'];

    public function up(): void
    {
        foreach (self::PERMISOS as $nombre) {
            Permission::firstOrCreate(['name' => $nombre, 'guard_name' => 'web']);
        }

        $permisoIds = Permission::whereIn('name', self::PERMISOS)->pluck('id');
        $adminRoles = DB::table('roles')->where('name', 'admin')->pluck('id');

        foreach ($adminRoles as $roleId) {
            foreach ($permisoIds as $permisoId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permisoId,
                    'role_id'       => $roleId,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', self::PERMISOS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
