<?php

namespace App\Console\Commands;

use App\Services\DesktopReleaseService;
use Illuminate\Console\Command;

class SyncDesktopReleases extends Command
{
    protected $signature = 'desktop:sync';

    protected $description = 'Revisa en GitHub los instalables en proceso y los guarda como borrador';

    public function handle(DesktopReleaseService $service): int
    {
        $service->sincronizar();

        return self::SUCCESS;
    }
}
