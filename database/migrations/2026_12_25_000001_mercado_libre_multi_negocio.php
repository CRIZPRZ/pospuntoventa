<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mercado Libre para muchos negocios: la aplicación es de EventPOS (client_id/secret en .env), las llaves
 * se guardan cifradas y cada orden se registra una sola vez en `meli_ordenes`.
 */
return new class extends Migration
{
    private const SECRETOS = ['client_secret', 'access_token', 'refresh_token'];

    public function up(): void
    {
        Schema::table('mercado_libre_config', function (Blueprint $table) {
            $table->string('client_id')->nullable()->change();
            $table->text('client_secret')->nullable()->change();
            $table->timestamp('conectado_at')->nullable();
            $table->timestamp('ordenes_revisadas_at')->nullable();
            $table->string('error')->nullable();
            $table->index('seller_id');
        });
        DB::table('mercado_libre_config')->get()->each(function ($c) {
            $datos = [];
            foreach (self::SECRETOS as $campo) {
                if (filled($c->$campo)) {
                    $datos[$campo] = Crypt::encryptString($c->$campo);
                }
            }
            // El modo de prueba separado ya no existe: se prueba conectando un usuario de prueba.
            DB::table('mercado_libre_config')->where('id', $c->id)->update($datos + [
                'active' => $c->active && filled($c->access_token), 'sandbox_mode' => false,
                'test_user' => null, 'test_access_token' => null, 'test_refresh_token' => null, 'test_token_expires_at' => null,
                'conectado_at' => filled($c->access_token) ? now() : null, 'ordenes_revisadas_at' => filled($c->access_token) ? now() : null,
            ]);
        });

        Schema::table('producto_meli', function (Blueprint $table) {
            $table->foreignId('empresa_id')->nullable()->after('id')->constrained('empresas')->cascadeOnDelete();
        });
        DB::table('producto_meli')->update(['empresa_id' => DB::raw('(SELECT p.empresa_id FROM productos p WHERE p.id = producto_meli.producto_id)')]);

        Schema::create('meli_ordenes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->unsignedBigInteger('meli_order_id')->unique();
            $table->unsignedBigInteger('pack_id')->nullable();
            $table->string('status', 40);
            $table->timestamp('fecha');
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('comision', 12, 2)->default(0);
            $table->string('comprador')->nullable();
            // [{meli_item_id, titulo, cantidad, precio, comision, piezas: [{producto_id, cantidad}]}]: `piezas` = lo que se descontó.
            $table->json('items');
            $table->timestamp('descontada_at')->nullable();
            $table->timestamp('regresada_at')->nullable();
            $table->string('aviso')->nullable();
            $table->timestamps();
            $table->index(['empresa_id', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meli_ordenes');
        Schema::table('producto_meli', fn (Blueprint $table) => $table->dropConstrainedForeignId('empresa_id'));
        DB::table('mercado_libre_config')->get()->each(function ($c) {
            $datos = [];
            foreach (self::SECRETOS as $campo) {
                if (filled($c->$campo)) {
                    $datos[$campo] = Crypt::decryptString($c->$campo);
                }
            }
            if ($datos) {
                DB::table('mercado_libre_config')->where('id', $c->id)->update($datos);
            }
        });
        Schema::table('mercado_libre_config', function (Blueprint $table) {
            $table->dropIndex(['seller_id']);
            $table->dropColumn(['conectado_at', 'ordenes_revisadas_at', 'error']);
        });
    }
};
