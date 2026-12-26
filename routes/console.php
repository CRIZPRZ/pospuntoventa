<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ml:revisar')->everyTenMinutes()->withoutOverlapping(30)->runInBackground();
Schedule::command('ml:revisar --existencias')->dailyAt('09:30')->withoutOverlapping(60)->runInBackground(); // 3:30 am en México

// Facturas de EventPOS que Fiscor sigue timbrando: guardar UUID/XML y mandar correo.
Schedule::command('fiscor:sync')->everyMinute()->withoutOverlapping(5);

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

// Foto del valor del inventario con que cerró ayer cada negocio. Si una noche no corre, Reportes reconstruye ese día.
Schedule::call(function (\App\Services\EvolucionInventarioService $service) {
    $ayer = now(\App\Support\Fechas::tz())->subDay()->toDateString();
    foreach (\Illuminate\Support\Facades\DB::table('empresas')->pluck('id') as $empresaId) {
        rescue(fn () => $service->tomarFoto((int) $empresaId, $ayer));
    }
})->dailyAt('00:05')->timezone(\App\Support\Fechas::tz())->name('foto-inventario');
