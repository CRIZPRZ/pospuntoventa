<?php

namespace App\Console\Commands;

use App\Services\RevisionCuentasService;
use Illuminate\Console\Command;

class RevisarCuentas extends Command
{
    protected $signature = 'cuentas:revisar {--avisar : Guarda el resultado y manda correo si hay algo nuevo}';

    protected $description = 'Revisa que deudas, pagos, cajas, existencias y facturas cuadren en todos los negocios (no corrige)';

    public function handle(RevisionCuentasService $service): int
    {
        $hallazgos = $service->ejecutar((bool) $this->option('avisar'))['hallazgos'];
        if (! $hallazgos) {
            $this->info('Todo cuadra.');

            return self::SUCCESS;
        }
        $this->table(['Negocio', 'Qué', 'Detalle'], array_map(fn ($h) => [$h['empresa'], $h['titulo'], $h['detalle']], $hallazgos));
        $this->warn(count($hallazgos) . ' por revisar. No se cambió nada.');

        return self::SUCCESS;
    }
}
