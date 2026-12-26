<?php

namespace App\Support;

use Mike42\Escpos\PrintConnectors\FilePrintConnector;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Mike42\Escpos\PrintConnectors\PrintConnector;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;

/**
 * Impresora conectada al SERVIDOR (red, USB del servidor o Windows). Solo sirve cuando EventPOS corre
 * en la misma red que la impresora. La dirección la escribe cada negocio, así que en un servidor
 * compartido se apaga: con ella se podría escribir en archivos del servidor o llegar a sus servicios
 * internos. En la nube se imprime con el navegador o por USB directo, desde la computadora del cajero.
 */
class ConectorImpresora
{
    /** Manda a la impresora los bytes que ya armó el frontend (ticketLayout.js), para que salga idéntico a la vista previa. */
    public static function enviar(array $impresion, string $base64): void
    {
        $bytes = base64_decode($base64, true);
        if ($bytes === false || $bytes === '') {
            throw new \RuntimeException('El ticket llegó dañado. Intenta de nuevo.');
        }

        $conector = self::abrir($impresion);
        try {
            $conector->write($bytes);
        } finally {
            $conector->finalize();
        }
    }

    public static function abrir(array $impresion): PrintConnector
    {
        if (! config('app.impresion_servidor')) {
            throw new \RuntimeException('Esta conexión no funciona por internet. En Configuración → Impresión elige "USB directo" o "Navegador".');
        }

        $conexion = $impresion['conexion_tipo'] ?? 'red';

        if ($conexion === 'usb') {
            $dispositivo = (string) ($impresion['dispositivo_usb'] ?? '/dev/usb/lp0');
            // Solo impresoras: cualquier otra ruta sería escribir en un archivo del servidor.
            if (! preg_match('#^/dev/(usb/lp|ttyUSB|ttyACM|ttyS)\d+\z#', $dispositivo)) {
                throw new \RuntimeException('La ruta del dispositivo no es de una impresora. Ejemplo: /dev/usb/lp0');
            }

            return new FilePrintConnector($dispositivo);
        }
        if ($conexion === 'windows') {
            return new WindowsPrintConnector((string) ($impresion['impresora_nombre'] ?? 'Impresora'));
        }

        return new NetworkPrintConnector((string) ($impresion['impresora_ip'] ?? '192.168.1.100'), (int) ($impresion['impresora_puerto'] ?? 9100), 5);
    }
}
