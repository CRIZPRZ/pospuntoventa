<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Historial de importaciones de Excel: guarda cómo estaba cada producto para poder revertir la carga. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('importaciones_productos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('archivo')->nullable();
            $table->unsignedInteger('creados')->default(0);
            $table->unsignedInteger('actualizados')->default(0);
            $table->unsignedInteger('con_error')->default(0);
            $table->json('catalogos')->nullable();  // categorías/marcas/proveedores que dio de alta la carga
            $table->json('resultado')->nullable();  // resumen de la reversión
            $table->timestamp('revertida_at')->nullable();
            $table->foreignId('revertida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['empresa_id', 'sucursal_id', 'id']);
        });

        Schema::create('importacion_producto_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('importacion_id')->constrained('importaciones_productos')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->string('accion', 12); // creado | actualizado
            $table->json('antes')->nullable();
            $table->json('despues');
            $table->integer('stock_delta')->default(0);
            $table->unsignedBigInteger('movimiento_id')->default(0); // último movimiento del kardex al importar
            $table->unique(['importacion_id', 'producto_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('importacion_producto_items');
        Schema::dropIfExists('importaciones_productos');
    }
};
