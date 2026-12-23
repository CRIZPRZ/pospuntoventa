<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Piezas desde las que aplica `precio_mayoreo`. Vacío o 0 = el general del negocio.
        Schema::table('productos', fn (Blueprint $table) => $table->unsignedInteger('mayoreo_desde')->nullable()->after('precio_mayoreo'));
    }

    public function down(): void
    {
        Schema::table('productos', fn (Blueprint $table) => $table->dropColumn('mayoreo_desde'));
    }
};
