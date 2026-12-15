<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices para consultas por día: corte, listado de ventas, reportes y dashboard
 * filtran por sucursal/empresa + rango de created_at. Sin ellos MySQL recorre
 * todas las ventas de la sucursal en cada consulta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->index(['sucursal_id', 'created_at'], 'ventas_sucursal_created_index');
            $table->index(['empresa_id', 'created_at'], 'ventas_empresa_created_index');
        });
        Schema::table('cajas', function (Blueprint $table) {
            $table->index(['sucursal_id', 'estado'], 'cajas_sucursal_estado_index');
            $table->index(['sucursal_id', 'abierta_at'], 'cajas_sucursal_abierta_index');
        });
        Schema::table('abonos', function (Blueprint $table) {
            $table->index(['empresa_id', 'created_at'], 'abonos_empresa_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropIndex('ventas_sucursal_created_index');
            $table->dropIndex('ventas_empresa_created_index');
        });
        Schema::table('cajas', function (Blueprint $table) {
            $table->dropIndex('cajas_sucursal_estado_index');
            $table->dropIndex('cajas_sucursal_abierta_index');
        });
        Schema::table('abonos', function (Blueprint $table) {
            $table->dropIndex('abonos_empresa_created_index');
        });
    }
};
