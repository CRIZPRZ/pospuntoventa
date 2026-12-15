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
        //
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
