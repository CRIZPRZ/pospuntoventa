<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kardex: historial append-only de cada cambio de stock + entradas de mercancía
 * (surtido en lote). Los productos que ya tienen stock arrancan con un
 * movimiento "inicial" igual a su existencia actual: el historial previo no
 * existe y no se puede reconstruir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entradas_mercancia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->string('folio', 20);
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nota', 500)->nullable();
            $table->unsignedInteger('total_productos')->default(0);
            $table->unsignedInteger('total_piezas')->default(0);
            $table->decimal('total_costo', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['empresa_id', 'folio']);
            $table->index(['empresa_id', 'created_at']);
        });

        Schema::create('inventario_movimientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->nullOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            // inicial | venta | cancelacion | entrada | ajuste | importacion | mercado_libre
            $table->string('tipo', 20);
            $table->integer('cantidad');            // + entra, − sale
            $table->integer('stock_antes');
            $table->integer('stock_despues');
            $table->decimal('costo_unitario', 12, 2)->nullable();
            $table->string('referencia', 100)->nullable(); // folio de venta/entrada, etc.
            $table->string('nota', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('venta_id')->nullable()->constrained('ventas')->nullOnDelete();
            $table->foreignId('entrada_id')->nullable()->constrained('entradas_mercancia')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['producto_id', 'created_at']);
            $table->index(['empresa_id', 'created_at']);
            $table->index(['empresa_id', 'tipo']);
        });

        // Punto de partida: existencia actual de cada producto como "inicial".
        $ahora = now();
        DB::table('productos')
            ->whereNull('deleted_at')
            ->where('stock', '!=', 0)
            ->whereNotNull('empresa_id')
            ->orderBy('id')
            ->chunkById(500, function ($productos) use ($ahora) {
                DB::table('inventario_movimientos')->insert($productos->map(fn ($p) => [
                    'empresa_id'     => $p->empresa_id,
                    'sucursal_id'    => $p->sucursal_id,
                    'producto_id'    => $p->id,
                    'tipo'           => 'inicial',
                    'cantidad'       => (int) $p->stock,
                    'stock_antes'    => 0,
                    'stock_despues'  => (int) $p->stock,
                    'costo_unitario' => $p->precio_compra,
                    'nota'           => 'Existencia al activar el kardex',
                    'created_at'     => $ahora,
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventario_movimientos');
        Schema::dropIfExists('entradas_mercancia');
    }
};
