<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Códigos aprendidos al surtir desde la foto de un ticket de proveedor.
 * El proveedor imprime su propio código (a veces no es el código de barras) y
 * su propia descripción; cuando el usuario confirma "este renglón es este
 * producto", se guarda aquí para que el siguiente ticket se empareje solo.
 * clave = código normalizado, o "d:" + descripción normalizada si no hubo código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('producto_codigos_proveedor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->unsignedBigInteger('proveedor_id')->default(0); // 0 = sin proveedor (evita NULL en el unique)
            $table->string('clave', 191);
            $table->string('descripcion', 255)->nullable();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['empresa_id', 'proveedor_id', 'clave'], 'pcp_empresa_prov_clave_unique');
            $table->index(['empresa_id', 'clave']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('producto_codigos_proveedor');
    }
};
