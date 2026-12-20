<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un producto puede tener varios proveedores, cada uno con su último costo.
 * Aquí van TODOS, incluido el principal; `productos.proveedor_id` dice cuál es el principal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('producto_proveedor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->foreignId('proveedor_id')->constrained('proveedores')->cascadeOnDelete();
            $table->decimal('ultimo_costo', 10, 2)->nullable();
            $table->timestamps();
            $table->unique(['producto_id', 'proveedor_id']);
        });

        // El proveedor que ya tenía cada producto queda como principal, con su precio de compra como último costo.
        DB::table('producto_proveedor')->insertUsing(
            ['producto_id', 'proveedor_id', 'ultimo_costo', 'created_at', 'updated_at'],
            DB::table('productos')->whereNotNull('proveedor_id')
                ->selectRaw('id, proveedor_id, NULLIF(precio_compra, 0), CURRENT_TIMESTAMP, CURRENT_TIMESTAMP')
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('producto_proveedor');
    }
};
