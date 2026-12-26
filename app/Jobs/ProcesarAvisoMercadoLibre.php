<?php

namespace App\Jobs;

use App\Models\MercadoLibreConfig;
use App\Services\MercadoLibreService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Procesa un aviso de Mercado Libre. El aviso solo dice QUÉ cambió: los datos siempre se piden a su API. */
class ProcesarAvisoMercadoLibre implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [15, 60, 300, 900];

    public function __construct(public int $vendedorId, public string $tipo, public string $id) {}

    public function handle(): void
    {
        $config = MercadoLibreConfig::deVendedor($this->vendedorId);
        if (! $config) {
            return;
        }
        MercadoLibreService::enNegocio($config, fn (MercadoLibreService $ml) => $this->tipo === 'orders'
            ? $ml->procesarOrden((int) $this->id)
            : $ml->procesarPublicacion($this->id));
    }
}
