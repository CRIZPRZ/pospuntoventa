<?php

namespace App\Console\Commands;

use App\Models\CobroTerminal;
use App\Services\MercadoPagoService;
use Illuminate\Console\Command;

/** Respaldo del webhook: cierra los cobros que quedaron sin confirmar. */
class SyncMercadoPago extends Command
{
    protected $signature = 'mercadopago:sync';

    protected $description = 'Consulta los cobros con terminal pendientes y registra las ventas aprobadas';

    public function handle(MercadoPagoService $mp): int
    {
        CobroTerminal::withoutGlobalScopes()
            ->whereNotNull('order_id')
            ->whereBetween('created_at', [now()->subDays(2), now()->subSeconds(30)])
            ->where(fn ($q) => $q->where('estado', 'pendiente')
                ->orWhere(fn ($p) => $p->where('estado', 'aprobado')->whereNull('venta_id')->whereNull('error')))
            ->orderBy('id')->limit(100)->get()
            ->each(function (CobroTerminal $cobro) use ($mp) {
                try {
                    $mp->enNegocio($cobro, fn () => $mp->actualizar($cobro));
                } catch (\Throwable $e) {
                    $this->warn("Cobro {$cobro->id}: {$e->getMessage()}");
                }
            });

        return self::SUCCESS;
    }
}
