<?php

namespace App\Jobs;

use App\Models\MercadoLibreConfig;
use App\Models\Producto;
use App\Services\MercadoLibreService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Manda a Mercado Libre la existencia de un producto. La lee al ejecutarse, así que varios cambios
 * seguidos se juntan en un solo envío con el dato más reciente.
 */
class SubirExistenciaMercadoLibre implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $uniqueFor = 600;

    /** @var list<int> */
    public array $backoff = [15, 60, 300, 900];

    public function __construct(public int $empresaId, public int $productoId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->productoId;
    }

    public function handle(): void
    {
        $config = MercadoLibreConfig::withoutGlobalScopes()->where('empresa_id', $this->empresaId)->where('active', true)->first();
        if (! $config) {
            return;
        }
        MercadoLibreService::enNegocio($config, function (MercadoLibreService $ml) {
            // Eliminado también cuenta: su publicación debe quedar en 0.
            $producto = Producto::withTrashed()->find($this->productoId);
            if ($producto) {
                $ml->updateStock($producto);
            }
        });
    }
}
