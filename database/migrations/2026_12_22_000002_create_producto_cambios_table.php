<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Historial de cambios de los datos del producto (precio, nombre, categoría…). La existencia va en el kardex. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('producto_cambios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            // Movimiento de existencia hecho en el mismo guardado, si lo hubo.
            $table->foreignId('movimiento_id')->nullable()->constrained('inventario_movimientos')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('origen', 100)->nullable();
            $table->json('cambios'); // [{campo, antes, despues}] ya en texto legible
            $table->timestamp('created_at')->useCurrent();

            $table->index(['producto_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('producto_cambios');
    }
};
