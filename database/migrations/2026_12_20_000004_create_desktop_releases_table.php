<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Versiones del instalable de Windows: generadas en GitHub Actions o subidas a mano. Global, no es de ningún negocio. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desktop_releases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique(); // viaja en el nombre de la ejecución de GitHub para encontrarla
            $table->string('version', 20)->index();
            $table->string('estado', 20)->index(); // generando | borrador | publicada | retirada | error
            $table->string('avance')->nullable();
            $table->text('notas')->nullable();
            $table->text('error')->nullable();
            $table->unsignedTinyInteger('porcentaje')->default(100);
            $table->unsignedBigInteger('github_run_id')->nullable();
            $table->string('commit_sha', 40)->nullable();
            $table->string('sha512', 120)->nullable();
            $table->unsignedBigInteger('tamano')->nullable();
            $table->boolean('archivos')->default(false); // sus archivos siguen en el servidor
            $table->timestamp('publicada_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desktop_releases');
    }
};
