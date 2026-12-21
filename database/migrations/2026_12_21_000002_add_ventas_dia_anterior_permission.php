<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * 'ventas dia anterior' → capturar en el POS ventas de días pasados (antes solo admin).
 * Se da a los roles admin y a todos los que ya venden ('realizar ventas'); el dueño
 * puede quitarlo en Roles.
 */
return new class extends Migration
{
    private const PERMISO = 'ventas dia anterior';

    public function up(): void
    {
        $permiso = Permission::firstOrCreate(['name' => self::PERMISO, 'guard_name' => 'web']);

        $vender = Permission::where('name', 'realizar ventas')->value('id');
        $roles = DB::table('roles')->where('name', 'admin')->pluck('id');
        if ($vender) {
            $roles = $roles->merge(DB::table('role_has_permissions')->where('permission_id', $vender)->pluck('role_id'));
        }

        foreach ($roles->unique() as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permiso->id, 'role_id' => $roleId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', self::PERMISO)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
