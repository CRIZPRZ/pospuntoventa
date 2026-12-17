<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Lector de tickets de proveedor con IA; se elige con TICKET_IA_PROVIDER.
        $this->app->bind(\App\Services\TicketIa\LectorTicket::class, fn () => match (config('services.ticket_ia.provider')) {
            default => new \App\Services\TicketIa\GeminiLectorTicket(),
        });
    }

    public function boot(): void
    {
        // Token con last_used_at limitado a 1 escritura cada 5 min (ver App\Models\PersonalAccessToken).
        Sanctum::usePersonalAccessTokenModel(\App\Models\PersonalAccessToken::class);

        // El rol 'admin' de cada empresa tiene acceso total, igual que en el frontend
        // (Sidebar/RequirePermission). Sin esto, un admin registrado antes de que existiera
        // un permiso nuevo veía el menú pero el backend le respondía 403.
        Gate::before(function ($user) {
            return method_exists($user, 'hasRole') && $user->hasRole('admin') ? true : null;
        });

        // Lectura de tickets con IA: cuida la cuota (gratis) de la API por negocio.
        RateLimiter::for('ticket-ia', function (Request $request) {
            $key = 'empresa:' . ($request->user()?->empresa_id ?? $request->ip());
            return [
                Limit::perMinute(6)->by($key)->response(fn () => response()->json(['message' => 'Espera un minuto antes de leer otro ticket.'], 429)),
                Limit::perDay(60)->by($key)->response(fn () => response()->json(['message' => 'Se alcanzó el límite de tickets leídos por hoy.'], 429)),
            ];
        });

        RateLimiter::for('register', function (Request $request) {
            return [
                Limit::perMinute(5)->by($request->ip()),
                Limit::perHour(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('desktop-activate', function (Request $request) {
            return [
                Limit::perMinute(5)->by($request->ip()),
                Limit::perHour(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('whatsapp', function (Request $request) {
            $tenantId = app()->bound('tenant_id') ? (string) app('tenant_id') : 'no-tenant';
            $userId = (string) ($request->user()?->id ?? $request->ip());

            return Limit::perMinute(20)->by($tenantId . ':' . $userId);
        });

    }
}
