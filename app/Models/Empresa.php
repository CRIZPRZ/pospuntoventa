<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Empresa extends Model
{
    protected $fillable = [
        'nombre', 'slug', 'email', 'status',
        'plan_id', 'plan_vigente_hasta', 'plan_estado',
        'plan_precio_pactado', 'stripe_customer_id', 'stripe_subscription_id',
        'datos_facturacion', 'timbres_extra', 'pac_provider', 'whatsapp_provider',
        'credito_timbres', 'costo_timbre',
    ];

    protected $casts = [
        'plan_vigente_hasta'  => 'datetime',
        'datos_facturacion'   => 'array',
        // API key de Fiscor del negocio: cifrada en BD y nunca en las respuestas JSON.
        'fiscor_token'        => 'encrypted',
    ];

    protected $hidden = ['fiscor_token'];

    public static function generarSlug(string $nombre): string
    {
        $base = Str::slug($nombre);
        $slug = $base;
        $i = 1;
        while (static::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }

    public function usuarios(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Módulos que se activan/desactivan por empresa desde superadmin y NO dependen
     * del plan. Las sincronizaciones con el plan (renovación Stripe, cambio o borrado
     * de plan, PlanesSeeder, billing:audit-production) no los tocan; si no, lo que el
     * superadmin apaga se reactivaría solo en el siguiente cobro.
     */
    public const MODULOS_POR_EMPRESA = ['puntos_lealtad', 'inventario', 'marcas', 'promociones', 'reparto'];

    /**
     * Pantallas que viven dentro de otro módulo (submódulo => módulo del que depende).
     * Vienen prendidas: solo se apagan si el superadmin las apaga (fila con activo = false),
     * así que agregar una aquí no necesita migración. Todas van también en MODULOS_POR_EMPRESA.
     */
    public const SUBMODULOS = [
        'inventario'  => 'productos',
        'marcas'      => 'categorias',
        'promociones' => 'productos',
        'reparto'     => 'reportes',
    ];

    public function modulos(): HasMany
    {
        return $this->hasMany(EmpresaModulo::class);
    }

    /** Solo los módulos gobernados por el plan (excluye MODULOS_POR_EMPRESA). */
    public function modulosDePlan(): HasMany
    {
        return $this->modulos()->whereNotIn('modulo_key', self::MODULOS_POR_EMPRESA);
    }

    public function tieneModulo(string $key): bool
    {
        return in_array($key, $this->modulosActivos(), true);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function license(): HasOne
    {
        return $this->hasOne(License::class);
    }

    public function modulosActivos(): array
    {
        return self::activosDe($this->modulos()->get(['modulo_key', 'activo']));
    }

    /** Módulos prendidos más los submódulos que nadie apagó y cuyo módulo está prendido. */
    public static function activosDe(iterable $filas): array
    {
        $estado = collect($filas)->pluck('activo', 'modulo_key');
        $activos = $estado->filter()->keys()->reject(fn ($key) => isset(self::SUBMODULOS[$key]));
        $sub = collect(self::SUBMODULOS)
            ->filter(fn ($padre, $key) => $activos->contains($padre) && ($estado[$key] ?? true))->keys();

        return $activos->concat($sub)->values()->all();
    }

    /** Deja prendidos solo los elegidos. Un submódulo que no viene se apaga a propósito. */
    public function guardarModulos(array $elegidos): void
    {
        foreach (array_unique([...$elegidos, ...array_keys(self::SUBMODULOS)]) as $key) {
            $this->modulos()->create(['modulo_key' => $key, 'activo' => in_array($key, $elegidos, true)]);
        }
    }

    public function trialVigente(): bool
    {
        return in_array($this->plan_estado ?? 'sin_plan', ['trial', 'sin_plan'], true)
            && (bool) $this->plan_vigente_hasta?->isFuture();
    }

    public function accesoSistemaVigente(): bool
    {
        $estado = $this->plan_estado ?? 'sin_plan';

        if ($estado === 'activo') {
            return $this->planVigente();
        }

        return $this->trialVigente();
    }

    public function limiteSucursales(): int
    {
        if ($this->trialVigente()) {
            return 1;
        }

        if (($this->plan_estado ?? null) === 'activo' && $this->plan) {
            return (int) $this->plan->max_sucursales;
        }

        return 0;
    }

    public function limiteUsuarios(): int
    {
        if ($this->trialVigente()) {
            return 1;
        }

        if (($this->plan_estado ?? null) === 'activo' && $this->plan) {
            return (int) $this->plan->max_usuarios;
        }

        return 0;
    }

    public function planVigente(): bool
    {
        if (! $this->plan_id) return false;
        if (! $this->plan_vigente_hasta) return true; // sin fecha = siempre vigente
        return $this->plan_vigente_hasta->isFuture();
    }
}
