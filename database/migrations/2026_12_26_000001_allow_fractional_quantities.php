<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Venta a granel (kg, litro, metro): existencias y cantidades aceptan fracciones. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->decimal('stock', 13, 3)->default(0)->change();
            $table->decimal('stock_minimo', 13, 3)->default(0)->change();
        });
        // Nadie usaba la unidad: lo que no sea "pieza" se dejaría vender con fracciones sin que el negocio lo pidiera.
        DB::table('productos')->where('unidad', '!=', 'pieza')->update(['unidad' => 'pieza']);

        Schema::table('venta_items', function (Blueprint $table) {
            // 5 decimales: "$50 de jamón" a $180 el kilo son 0.27778 kg, que cobran $50.00 exactos.
            $table->decimal('cantidad', 14, 5)->change();
            $table->string('unidad', 10)->nullable(); // kg | litro | metro; null = pieza
        });
        Schema::table('inventario_movimientos', function (Blueprint $table) {
            $table->decimal('cantidad', 13, 3)->change();
            $table->decimal('stock_antes', 13, 3)->change();
            $table->decimal('stock_despues', 13, 3)->change();
        });
        Schema::table('entradas_mercancia', fn (Blueprint $table) => $table->decimal('total_piezas', 13, 3)->default(0)->change());
        Schema::table('importacion_producto_items', fn (Blueprint $table) => $table->decimal('stock_delta', 13, 3)->default(0)->change());
        Schema::table('inventario_diario', fn (Blueprint $table) => $table->decimal('unidades', 16, 3)->change());
        Schema::table('cotizacion_items', fn (Blueprint $table) => $table->decimal('cantidad', 13, 3)->default(1)->change());
        Schema::table('pedido_items', fn (Blueprint $table) => $table->decimal('cantidad', 13, 3)->change());
    }

    /** Vuelve a enteros: se pierden las fracciones. */
    public function down(): void
    {
        Schema::table('pedido_items', fn (Blueprint $table) => $table->decimal('cantidad', 10, 2)->change());
        Schema::table('cotizacion_items', fn (Blueprint $table) => $table->decimal('cantidad', 10, 2)->default(1)->change());
        Schema::table('inventario_diario', fn (Blueprint $table) => $table->bigInteger('unidades')->change());
        Schema::table('importacion_producto_items', fn (Blueprint $table) => $table->integer('stock_delta')->default(0)->change());
        Schema::table('entradas_mercancia', fn (Blueprint $table) => $table->unsignedInteger('total_piezas')->default(0)->change());
        Schema::table('inventario_movimientos', function (Blueprint $table) {
            $table->integer('cantidad')->change();
            $table->integer('stock_antes')->change();
            $table->integer('stock_despues')->change();
        });
        Schema::table('venta_items', function (Blueprint $table) {
            $table->dropColumn('unidad');
            $table->integer('cantidad')->change();
        });
        Schema::table('productos', function (Blueprint $table) {
            $table->integer('stock')->default(0)->change();
            $table->integer('stock_minimo')->default(0)->change();
        });
    }
};
