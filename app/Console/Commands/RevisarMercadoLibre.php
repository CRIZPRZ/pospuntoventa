<?php

namespace App\Console\Commands;

use App\Models\MercadoLibreConfig;
use App\Services\MercadoLibreService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Por cada negocio conectado: renueva el acceso si está por vencer y revisa las ventas con cambios,
 * por si se perdió un aviso. La falla de un negocio no detiene a los demás.
 */
class RevisarMercadoLibre extends Command
{
    protected $signature = 'ml:revisar {--existencias : Además vuelve a mandar la existencia de todo lo publicado}';

    protected $description = 'Revisa ventas de Mercado Libre y mantiene viva la conexión de cada negocio';

    public function handle(): int
    {
        MercadoLibreConfig::withoutGlobalScopes()->where('active', true)->orderBy('id')->each(function (MercadoLibreConfig $config) {
            try {
                MercadoLibreService::enNegocio($config, function (MercadoLibreService $ml) use ($config) {
                    $n = $ml->revisarOrdenes();
                    if ($this->option('existencias') && $config->auto_sync_stock) {
                        $ml->syncAllStock();
                    }
                    $this->info("Negocio {$config->empresa_id}: {$n} venta(s) revisadas");
                });
            } catch (\Throwable $e) {
                $this->error("Negocio {$config->empresa_id}: {$e->getMessage()}");
                Log::error('ml.revisar_error', ['empresa' => $config->empresa_id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        });

        return self::SUCCESS;
    }
}
