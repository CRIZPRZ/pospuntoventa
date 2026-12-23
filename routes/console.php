<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ml:refresh-token')->hourly();

// Facturas de EventPOS que Fiscor sigue timbrando: guardar UUID/XML y mandar correo.
Schedule::command('fiscor:sync')->everyMinute()->withoutOverlapping(5);

// Cobros en terminal sin confirmar (respaldo del webhook) y renovación de accesos de Mercado Pago (duran 180 días).
Schedule::command('mercadopago:sync')->everyMinute()->withoutOverlapping(5);
Schedule::command('mercadopago:refresh-tokens')->dailyAt('10:00');

// Instalable de Windows: traer de GitHub las versiones que se están generando (en segundo plano: descarga ~110 MB).
Schedule::command('desktop:sync')->everyMinute()->withoutOverlapping(15)->runInBackground();

// Vencer cotizaciones cuya fecha_vencimiento ya pasó
Schedule::call(function () {
    \App\Models\Cotizacion::withoutGlobalScopes()
        ->whereIn('status', ['borrador', 'enviada'])
        ->whereNotNull('fecha_vencimiento')
        ->whereDate('fecha_vencimiento', '<', now()->toDateString())
        ->update(['status' => 'vencida']);
})->dailyAt('01:00')->name('vencer-cotizaciones');

// Cortes compartidos cuyo enlace ya venció
Schedule::call(fn () => \App\Models\CorteCompartido::where('expira_at', '<', now())->delete())->dailyAt('09:00')->name('borrar-cortes-compartidos');
