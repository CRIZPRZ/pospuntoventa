<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Cuándo se canceló cada venta y permiso para ver el detector de fugas. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->timestamp('cancelada_at')->nullable()->after('cancelada_por');
            $table->index(['empresa_id', 'cancelada_at']);
        });

        // Las ya canceladas: la fecha está en el kardex; sin movimientos, la última vez que cambió la venta.
        DB::statement("UPDATE ventas SET cancelada_at = COALESCE((SELECT MIN(m.created_at) FROM inventario_movimientos m
            WHERE m.venta_id = ventas.id AND m.tipo = 'cancelacion'), updated_at) WHERE estado = 'cancelada'");

        // Solo admin: habla del personal. Para los demás roles lo decide el dueño en Roles.
        $permiso = Permission::firstOrCreate(['name' => 'ver fugas', 'guard_name' => 'web']);
        foreach (DB::table('roles')->where('name', 'admin')->pluck('id') as $rol) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permiso->id, 'role_id' => $rol]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            // MySQL usa este índice para la llave foránea de empresa_id si no hay otro; ya existe (empresa_id, created_at).
            $table->dropIndex(['empresa_id', 'cancelada_at']);
            $table->dropColumn('cancelada_at');
        });
        Permission::where('name', 'ver fugas')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
