<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Foto del valor del inventario al terminar cada día (con los precios de ese día). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventario_diario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->unsignedBigInteger('sucursal_id')->default(0); // 0 = productos sin sucursal
            $table->date('fecha');
            $table->bigInteger('unidades');
            $table->decimal('costo', 14, 2);
            $table->decimal('venta', 14, 2);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['empresa_id', 'sucursal_id', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventario_diario');
    }
};
