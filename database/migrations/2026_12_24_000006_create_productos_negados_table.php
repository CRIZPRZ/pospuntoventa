<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lo que un cliente pidió y no había: productos agotados o que el negocio no maneja (sin `producto_id`). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('productos_negados', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->foreignId('producto_id')->nullable()->constrained('productos')->nullOnDelete();
            $table->string('nombre', 150);
            $table->unsignedInteger('piezas');              // suma de lo que han pedido
            $table->unsignedInteger('veces')->default(1);   // cuántas veces lo pidieron
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cerrado_at')->nullable();    // ya llegó o se quitó de la lista
            $table->timestamps();

            $table->index(['empresa_id', 'cerrado_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('productos_negados');
    }
};
