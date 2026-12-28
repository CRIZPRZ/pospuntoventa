<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Entregar un pedido registra su venta (`pedidos.venta_id`), pagada con lo que el cliente ya había dejado
 * (método `anticipo`). El estado `listo` y ese método no cabían en los enum: pasan a texto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->string('status', 20)->default('pendiente')->change();
        });
        Schema::table('pedidos', function (Blueprint $table) {
            $table->foreignId('venta_id')->nullable()->constrained('ventas')->nullOnDelete();
            $table->index(['empresa_id', 'fecha_entrega']);
        });
        Schema::table('ventas', fn (Blueprint $table) => $table->string('tipo_pago', 20)->default('efectivo')->change());
        Schema::table('pagos', fn (Blueprint $table) => $table->string('metodo', 20)->default('efectivo')->change());
    }

    public function down(): void
    {
        // Los estados y métodos se quedan como texto: volver al enum perdería los nuevos.
        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('venta_id');
            $table->index('empresa_id');
            $table->dropIndex(['empresa_id', 'fecha_entrega']);
        });
    }
};
