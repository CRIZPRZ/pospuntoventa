<?php

namespace App\Services\TicketIa;

use Illuminate\Http\UploadedFile;

/**
 * Lee la foto de un ticket de compra a proveedor y devuelve sus renglones.
 * El proveedor de IA se elige con TICKET_IA_PROVIDER (config services.ticket_ia.provider).
 */
interface LectorTicket
{
    /**
     * @param  UploadedFile[]  $fotos  una o varias fotos del mismo ticket (tickets largos)
     * @return array{proveedor: ?string, total: ?float, total_articulos: ?float,
     *               lineas: array<int, array{codigo: ?string, descripcion: string, marca?: ?string, cantidad: ?float, precio_unitario: ?float, importe: ?float}>}
     *
     * @throws TicketIaException con un mensaje listo para mostrar al usuario
     */
    public function leer(array $fotos): array;
}
