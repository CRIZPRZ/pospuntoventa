<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campos personalizados de producto por negocio (ej. Talla, Color, Material).
 * Los valores viven en productos.atributos (JSON) con la llave = id del campo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campos_producto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('nombre', 60);
            $table->string('tipo', 10)->default('texto'); // texto | numero | lista
            $table->json('opciones')->nullable();          // valores de un campo tipo lista
            $table->boolean('mostrar_en_tabla')->default(false);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestamps();
            $table->unique(['empresa_id', 'nombre']);
        });

        Schema::table('productos', function (Blueprint $table) {
            $table->json('atributos')->nullable()->after('marca_id');
        });
    }

    public function down(): void
    {
        Schema::table('productos', fn (Blueprint $table) => $table->dropColumn('atributos'));
        Schema::dropIfExists('campos_producto');
    }
};
