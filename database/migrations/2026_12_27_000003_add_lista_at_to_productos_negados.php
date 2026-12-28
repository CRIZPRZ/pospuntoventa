<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cuándo salió este negado en la lista de compra (Excel) que se llevaron a surtir. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos_negados', function (Blueprint $table) {
            $table->timestamp('lista_at')->nullable()->after('cerrado_at');
        });
    }

    public function down(): void
    {
        Schema::table('productos_negados', fn (Blueprint $table) => $table->dropColumn('lista_at'));
    }
};
