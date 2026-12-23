<?php

namespace App\Console\Commands;

use App\Models\MercadoPagoConfig;
use App\Services\MercadoPagoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RefreshMercadoPagoTokens extends Command
{
    protected $signature = 'mercadopago:refresh-tokens';

    protected $description = 'Renueva los accesos de Mercado Pago que vencen en menos de 30 días';

    public function handle(MercadoPagoService $mp): int
    {
        MercadoPagoConfig::withoutGlobalScopes()->whereNotNull('refresh_token')->where('token_expires_at', '<', now()->addDays(30))->get()
            ->each(function (MercadoPagoConfig $config) use ($mp) {
                try {
                    $mp->renovar($config);
                } catch (\Throwable $e) {
                    Log::error('mercadopago.renovacion', ['empresa_id' => $config->empresa_id, 'error' => $e->getMessage()]);
                }
            });

        return self::SUCCESS;
    }
}
