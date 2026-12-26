<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MercadoLibreConfig extends Model
{
    protected $table = 'mercado_libre_config';

    protected $fillable = [
        'empresa_id', 'client_id', 'client_secret', 'access_token', 'refresh_token',
        'token_expires_at', 'seller_id', 'seller_name', 'site_id', 'callback_url', 'active',
        'auto_sync_stock', 'auto_publish', 'conectado_at', 'ordenes_revisadas_at', 'error',
    ];

    protected $hidden = ['client_secret', 'access_token', 'refresh_token'];

    protected $casts = [
        'client_secret'        => 'encrypted',
        'access_token'         => 'encrypted',
        'refresh_token'        => 'encrypted',
        'token_expires_at'     => 'datetime',
        'conectado_at'         => 'datetime',
        'ordenes_revisadas_at' => 'datetime',
        'active'               => 'boolean',
        'auto_sync_stock'      => 'boolean',
        'auto_publish'         => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('empresa_id', app('tenant_id'));
            }
        });

        static::creating(function (self $model) {
            if (!$model->empresa_id && app()->bound('tenant_id')) {
                $model->empresa_id = app('tenant_id');
            }
        });
    }

    /** Conexión de una cuenta de Mercado Libre, sin importar el negocio (avisos y tareas programadas). */
    public static function deVendedor(int $sellerId): ?self
    {
        return static::withoutGlobalScopes()->where('active', true)->where('seller_id', $sellerId)->first();
    }

    public function hasValidToken(): bool
    {
        return $this->access_token && $this->token_expires_at?->isFuture();
    }

    public function isTokenExpiringSoon(): bool
    {
        return ! $this->token_expires_at || $this->token_expires_at->lte(now()->addMinutes(30));
    }
}
