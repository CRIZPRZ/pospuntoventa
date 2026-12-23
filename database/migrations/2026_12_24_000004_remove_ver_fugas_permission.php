<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Se quitó el detector de fugas: su permiso ya no abre nada. `ventas.cancelada_at` se conserva. */
return new class extends Migration
{
    public function up(): void
    {
        // Las asignaciones a roles y usuarios se borran en cascada.
        Permission::where('name', 'ver fugas')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::firstOrCreate(['name' => 'ver fugas', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
