<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - venta_items.producto_id nullable: "venta libre" desde el POS (renglón sin producto
 *   del catálogo, no mueve inventario).
 * - apartados_dinero.frecuencia: un gasto fijo mensual/bimestral se junta poco a poco
 *   en cada reparto en vez de pedir el monto completo cada vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venta_items', function (Blueprint $table) {
            $table->dropForeign(['producto_id']);
        });
        Schema::table('venta_items', function (Blueprint $table) {
            $table->unsignedBigInteger('producto_id')->nullable()->change();
            $table->foreign('producto_id')->references('id')->on('productos')->cascadeOnDelete();
        });

        Schema::table('apartados_dinero', function (Blueprint $table) {
            // reparto = cada reparto pide el monto completo (comportamiento anterior)
            $table->string('frecuencia', 12)->default('reparto')->after('valor');
        });
    }

    public function down(): void
    {
        Schema::table('apartados_dinero', function (Blueprint $table) {
            $table->dropColumn('frecuencia');
        });
        // No se regresa producto_id a NOT NULL: habría renglones de venta libre sin producto.
    }
};
