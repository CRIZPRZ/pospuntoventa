<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Puntos de lealtad pasa a ser un módulo por empresa (Empresa::MODULOS_POR_EMPRESA)
 * que el superadmin prende/apaga por cliente. Antes estaba siempre disponible, así que
 * las empresas existentes nacen con el módulo activo para no cambiarles nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('empresas')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('empresa_modulos')
                    ->whereColumn('empresa_modulos.empresa_id', 'empresas.id')
                    ->where('empresa_modulos.modulo_key', 'puntos_lealtad');
            })
            ->orderBy('id')
            ->pluck('id')
            ->chunk(500)
            ->each(function ($ids) use ($now) {
                DB::table('empresa_modulos')->insert($ids->map(fn ($id) => [
                    'empresa_id' => $id,
                    'modulo_key' => 'puntos_lealtad',
                    'activo'     => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        DB::table('empresa_modulos')->where('modulo_key', 'puntos_lealtad')->delete();
    }
};
