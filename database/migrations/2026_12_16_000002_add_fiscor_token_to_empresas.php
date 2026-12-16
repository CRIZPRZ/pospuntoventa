<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API key de Fiscor del negocio (cifrada con el cast `encrypted` de Empresa).
 * Solo se usa cuando el superadmin le asigna `pac_provider = fiscor`: el negocio
 * factura con su propia cuenta de Fiscor y paga ahí sus timbres.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->text('fiscor_token')->nullable()->after('pac_provider');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('fiscor_token');
        });
    }
};
