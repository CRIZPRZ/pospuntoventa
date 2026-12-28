<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Era enum('timbrado','cancelado') y MySQL rechazaba `en_proceso`, `cancellation_requested` y `error`:
 * la factura se emitía o se cancelaba en el PAC y la venta no se podía actualizar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->string('cfdi_status', 30)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Se queda como texto: volver al enum perdería los estados nuevos.
    }
};
