<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cuenta de Mercado Pago de cada negocio (OAuth). El dinero cae ahí, nunca en EventPOS.
        Schema::create('mercado_pago_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained('empresas')->cascadeOnDelete();
            $table->string('mp_user_id', 40);
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mercado_pago_terminales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->cascadeOnDelete();
            $table->string('terminal_id', 120);
            $table->string('nombre', 60);
            $table->timestamps();
            $table->unique(['empresa_id', 'terminal_id']);
        });

        Schema::create('cobros_terminal', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('caja_id')->nullable()->constrained('cajas')->nullOnDelete();
            $table->foreignId('venta_id')->nullable()->unique()->constrained('ventas')->nullOnDelete();
            // Lo genera el POS: es la referencia externa y la llave de idempotencia de la orden.
            $table->uuid('uuid')->unique();
            $table->string('terminal_id', 120);
            $table->decimal('monto', 12, 2);
            // pendiente | aprobado | rechazado | cancelado | expirado | reembolsado | sin_respuesta | error
            $table->string('estado', 20)->default('pendiente');
            $table->string('detalle', 80)->nullable();
            $table->string('order_id', 80)->nullable()->unique();
            $table->string('payment_id', 80)->nullable();
            $table->string('tarjeta', 40)->nullable();
            $table->json('venta_datos');
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->index(['estado', 'created_at']);
            $table->index(['empresa_id', 'terminal_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cobros_terminal');
        Schema::dropIfExists('mercado_pago_terminales');
        Schema::dropIfExists('mercado_pago_configs');
    }
};
