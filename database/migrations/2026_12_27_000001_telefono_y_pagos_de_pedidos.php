<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Teléfono del pedido y lo que el cliente ha dejado a cuenta (anticipos). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->string('telefono_cliente', 40)->nullable()->after('email_cliente');
        });

        // Una devolución de anticipo es un renglón en negativo: nada se borra ni se guarda un total aparte.
        Schema::create('pedido_pagos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->foreignId('pedido_id')->constrained('pedidos')->cascadeOnDelete();
            $table->decimal('monto', 12, 2);
            $table->string('metodo_pago', 20);
            $table->foreignId('caja_id')->nullable()->constrained('cajas')->nullOnDelete();
            $table->boolean('fuera_de_caja')->default(false);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['empresa_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_pagos');
        Schema::table('pedidos', fn (Blueprint $table) => $table->dropColumn('telefono_cliente'));
    }
};
