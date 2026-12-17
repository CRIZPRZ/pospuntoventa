<?php

namespace App\Console\Commands;

use App\Jobs\EnviarFacturaFiscor;
use App\Models\SuscripcionFactura;
use App\Models\Venta;
use App\Services\Pac\FiscorPac;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Corre cada minuto:
 * - Facturas de EventPOS que Fiscor dejó "en proceso": guarda UUID y XML y manda el correo.
 * - Ventas de negocios con Fiscor "en proceso": guarda UUID y XML (el correo lo manda Fiscor).
 * - Ventas con cancelación pendiente (el receptor debe aceptar en el SAT): cada 15 min
 *   consulta si quedó cancelada o si el receptor la rechazó (sigue vigente).
 */
class SyncFiscor extends Command
{
    protected $signature = 'fiscor:sync';

    protected $description = 'Actualiza las facturas de EventPOS que Fiscor sigue timbrando';

    public function handle(): int
    {
        $this->facturasEventPos();
        $this->ventas();

        return self::SUCCESS;
    }

    private function ventas(): void
    {
        Venta::query()
            ->with('empresa')
            ->where('cfdi_pac', FiscorPac::KEY)
            ->whereNotNull('cfdi_pac_id')
            ->where(fn ($q) => $q
                ->where('cfdi_status', FiscorPac::EN_PROCESO)
                ->orWhere(fn ($q) => $q->where('cfdi_status', 'cancellation_requested')->where('updated_at', '<', now()->subMinutes(15))))
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->each(function (Venta $venta) {
                $pendienteCancelar = $venta->cfdi_status === 'cancellation_requested';
                try {
                    $estado = (new FiscorPac($venta->empresa))->estado($venta->cfdi_pac_id, conXml: ! $pendienteCancelar);
                } catch (\Throwable $e) {
                    Log::warning('fiscor.sync_venta_error', ['venta' => $venta->id, 'error' => $e->getMessage()]);
                    if ($pendienteCancelar) {
                        $venta->touch();
                    }

                    return;
                }

                if ($pendienteCancelar) {
                    match ($estado['fiscal']) {
                        'cancelled' => $venta->update(['cfdi_status' => 'cancelado']),
                        'active'    => $venta->update(['cfdi_status' => 'timbrado']),
                        default     => $venta->touch(),
                    };

                    return;
                }

                if ($estado['status'] === 'error') {
                    // Sin CFDI: se puede volver a facturar (corrige con /retry en Fiscor).
                    $venta->update(['cfdi_status' => 'error']);
                    Log::warning('fiscor.venta_fallida', ['venta' => $venta->id, 'error' => $estado['error']]);

                    return;
                }
                if ($estado['status'] === 'timbrado') {
                    $venta->update(['cfdi_uuid' => $estado['uuid'], 'cfdi_xml' => $estado['xml'], 'cfdi_status' => 'timbrado']);
                    $this->info("Venta #{$venta->id} timbrada: {$estado['uuid']}");
                }
            });
    }

    private function facturasEventPos(): void
    {
        $pac = new FiscorPac();

        // Cancelaciones pendientes (el receptor debe aceptar en el SAT): cada 15 min.
        SuscripcionFactura::query()
            ->where('cfdi_pac', FiscorPac::KEY)
            ->where('cfdi_status', 'cancellation_requested')
            ->whereNotNull('cfdi_pac_id')
            ->where('updated_at', '<', now()->subMinutes(15))
            ->limit(50)
            ->get()
            ->each(function (SuscripcionFactura $factura) use ($pac) {
                try {
                    $fiscal = $pac->estado($factura->cfdi_pac_id, conXml: false)['fiscal'];
                } catch (\Throwable $e) {
                    $factura->touch();

                    return;
                }
                match ($fiscal) {
                    'cancelled' => $factura->update(['cfdi_status' => 'cancelado']),
                    'active'    => $factura->update(['cfdi_status' => 'timbrado']),
                    default     => $factura->touch(),
                };
            });

        SuscripcionFactura::with('empresa')
            ->where('cfdi_pac', FiscorPac::KEY)
            ->where('cfdi_status', FiscorPac::EN_PROCESO)
            ->whereNotNull('cfdi_pac_id')
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->each(function (SuscripcionFactura $factura) use ($pac) {
                try {
                    $estado = $pac->estado($factura->cfdi_pac_id);
                } catch (\Throwable $e) {
                    Log::warning('fiscor.sync_error', ['factura' => $factura->id, 'error' => $e->getMessage()]);

                    return;
                }

                if ($estado['status'] === 'error') {
                    $factura->update(['cfdi_status' => 'error']);
                    Log::error('fiscor.emision_fallida', ['factura' => $factura->id, 'error' => $estado['error']]);
                    $this->warn("Factura #{$factura->id}: {$estado['error']}");

                    return;
                }

                if ($estado['status'] !== 'timbrado') {
                    if ($factura->created_at->lt(now()->subDay())) {
                        Log::warning('fiscor.emision_atorada', ['factura' => $factura->id, 'pac_id' => $factura->cfdi_pac_id]);
                    }

                    return;
                }

                $factura->update(['cfdi_uuid' => $estado['uuid'], 'cfdi_xml' => $estado['xml'], 'cfdi_status' => 'timbrado']);
                $this->info("Factura #{$factura->id} timbrada: {$estado['uuid']}");

                $email = $factura->receptor['email'] ?? $factura->empresa?->email;
                if (! $email) {
                    return;
                }
                EnviarFacturaFiscor::dispatch($factura->id, $email);
            });
    }
}
