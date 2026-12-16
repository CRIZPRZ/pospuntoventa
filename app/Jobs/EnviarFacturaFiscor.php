<?php

namespace App\Jobs;

use App\Mail\FacturaSuscripcionMail;
use App\Models\SuscripcionFactura;
use App\Services\Pac\PacManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Manda por correo una factura de EventPOS timbrada en Fiscor.
 *
 * Fiscor genera el XML y el PDF unos segundos después del timbre (409
 * DOCUMENT_NOT_READY), así que esperar dentro de la petición dejaba el modal
 * "Generando..." ~30 s y, si el PDF tardaba más, el correo no salía aunque la
 * respuesta dijera "enviado". Este job reintenta con espera y además guarda el
 * XML en la factura si al timbrar todavía no estaba listo.
 */
class EnviarFacturaFiscor implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 8;

    public function __construct(public int $facturaId, public string $email) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [20, 40, 60, 120, 300, 600, 1200];
    }

    public function handle(): void
    {
        $factura = SuscripcionFactura::find($this->facturaId);
        if (! $factura || $factura->cfdi_status !== 'timbrado' || ! $factura->cfdi_pac_id) {
            return;
        }

        $pac = PacManager::make($factura->cfdi_pac);

        $xml = $factura->cfdi_xml;
        if (! $xml) {
            $xml = $pac->descargarXml([], $factura->cfdi_pac_id);
            $factura->update(['cfdi_xml' => $xml]);
        }
        $pdf = base64_encode($pac->descargarPdf(['cfdi_xml' => $xml], $factura->cfdi_pac_id));

        Mail::to($this->email)->send(new FacturaSuscripcionMail($factura, $xml, $pdf));
    }

    public function failed(\Throwable $e): void
    {
        Log::error('fiscor.correo_error', ['factura' => $this->facturaId, 'email' => $this->email, 'error' => $e->getMessage()]);
    }
}
