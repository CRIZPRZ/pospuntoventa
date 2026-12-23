<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lo que el negocio ya le pidió a un proveedor y todavía no llega. Al recibirlo se vuelve una entrada de mercancía. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedidos_proveedor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->string('folio', 20);
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estado', 12)->default('pendiente'); // pendiente | recibido | cancelado
            $table->json('items');                              // [{producto_id, nombre, cantidad, costo}]
            $table->foreignId('entrada_id')->nullable()->constrained('entradas_mercancia')->nullOnDelete();
            $table->timestamps();

            $table->unique(['empresa_id', 'folio']);
            $table->index(['empresa_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedidos_proveedor');
    }
};
