<?php

namespace App\Services;

use App\Events\VentaCompletada;
use App\Exceptions\MercadoPagoException;
use App\Models\Caja;
use App\Models\CobroTerminal;
use App\Models\MercadoPagoConfig;
use App\Models\MercadoPagoTerminal;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Cobro con terminal Point de Mercado Pago (Orders API).
 *
 * El POS manda la venta completa; aquí se crea la orden en la terminal y la venta se
 * registra en el SERVIDOR cuando Mercado Pago confirma el pago (webhook, consulta del POS
 * o `mercadopago:sync`, lo que llegue primero). Así, cerrar el navegador o quedarse sin
 * internet no deja un cobro sin venta. Un cobro genera como máximo una venta.
 */
class MercadoPagoService
{
    private const API = 'https://api.mercadopago.com';

    /** Lo que espera la terminal antes de vencer el cobro. */
    private const MINUTOS_ESPERA = 5;

    private const ESTADOS = [
        'processed' => 'aprobado',
        'refunded'  => 'reembolsado',
        'canceled'  => 'cancelado',
        'expired'   => 'expirado',
        'failed'    => 'rechazado',
    ];

    // ── Conexión de la cuenta (OAuth) ────────────────────────────────────────

    public static function configurado(): bool
    {
        return filled(config('services.mercadopago.client_id')) && filled(config('services.mercadopago.client_secret'));
    }

    public static function redirectUri(): string
    {
        return config('services.mercadopago.redirect_uri') ?: config('app.frontend_url') . '/mercado-pago/callback';
    }

    public function authUrl(User $user): string
    {
        if (! self::configurado()) {
            throw new MercadoPagoException('Mercado Pago todavía no está disponible en EventPOS. Contacta a soporte.');
        }

        $state = Str::random(48);
        $verifier = Str::random(64);
        Cache::put("mp-oauth-{$state}", ['user_id' => $user->id, 'empresa_id' => $user->empresa_id, 'verifier' => $verifier], now()->addMinutes(20));

        return 'https://auth.mercadopago.com/authorization?' . http_build_query([
            'client_id'             => config('services.mercadopago.client_id'),
            'response_type'         => 'code',
            'platform_id'           => 'mp',
            'state'                 => $state,
            'redirect_uri'          => self::redirectUri(),
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** El `state` solo sirve al mismo usuario que inició la conexión, una vez. */
    public function conectar(User $user, string $code, string $state): MercadoPagoConfig
    {
        $guardado = Cache::pull("mp-oauth-{$state}");
        if (! $guardado || $guardado['user_id'] !== $user->id || $guardado['empresa_id'] !== $user->empresa_id) {
            throw new MercadoPagoException('La conexión venció o se inició con otro usuario. Vuelve a conectar desde Configuración.');
        }

        $datos = $this->pedirToken([
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => self::redirectUri(),
            'code_verifier' => $guardado['verifier'],
        ]);

        return DB::transaction(function () use ($user, $datos) {
            $anterior = MercadoPagoConfig::where('empresa_id', $user->empresa_id)->first();
            // Otra cuenta: sus terminales son otras.
            if ($anterior && $anterior->mp_user_id !== (string) $datos['user_id']) {
                $this->exigirSinPendientes();
                MercadoPagoTerminal::query()->delete();
            }

            return MercadoPagoConfig::updateOrCreate(['empresa_id' => $user->empresa_id], self::camposToken($datos) + ['mp_user_id' => (string) $datos['user_id']]);
        });
    }

    public function desconectar(): void
    {
        $this->exigirSinPendientes();
        DB::transaction(function () {
            MercadoPagoTerminal::query()->delete();
            MercadoPagoConfig::query()->delete();
        });
    }

    /** El refresh_token es de un solo uso: el candado evita que dos procesos lo gasten a la vez. */
    public function renovar(MercadoPagoConfig $config): MercadoPagoConfig
    {
        return Cache::lock("mp-refresh-{$config->empresa_id}", 60)->block(30, function () use ($config) {
            $antes = $config->token_expires_at;
            $config->refresh();
            if ($antes && $config->token_expires_at?->gt($antes)) {
                return $config;
            }
            if (! $config->refresh_token) {
                throw new MercadoPagoException('El acceso a Mercado Pago venció. Vuelve a conectar la cuenta en Configuración.');
            }
            $config->update(self::camposToken($this->pedirToken(['grant_type' => 'refresh_token', 'refresh_token' => $config->refresh_token])));

            return $config;
        });
    }

    private static function camposToken(array $datos): array
    {
        return [
            'access_token'     => $datos['access_token'],
            'refresh_token'    => $datos['refresh_token'] ?? null,
            'token_expires_at' => now()->addSeconds((int) ($datos['expires_in'] ?? 15552000)),
        ];
    }

    private function pedirToken(array $datos): array
    {
        try {
            $res = Http::acceptJson()->timeout(20)->post(self::API . '/oauth/token', $datos + [
                'client_id'     => config('services.mercadopago.client_id'),
                'client_secret' => config('services.mercadopago.client_secret'),
            ]);
        } catch (ConnectionException) {
            throw new MercadoPagoException('No se pudo conectar con Mercado Pago. Intenta de nuevo.');
        }

        if ($res->failed() || ! $res->json('access_token') || ! $res->json('user_id')) {
            Log::warning('mercadopago.oauth', ['status' => $res->status(), 'error' => $res->json('error')]);
            throw new MercadoPagoException('Mercado Pago no autorizó la conexión. Vuelve a conectar la cuenta en Configuración.');
        }

        return $res->json();
    }

    // ── Terminales ───────────────────────────────────────────────────────────

    /** Terminales de la cuenta del negocio, tal como las ve Mercado Pago. */
    public function terminalesDeLaCuenta(int $empresaId): array
    {
        $res = $this->exigirExito($this->api($empresaId, 'get', '/terminals/v1/list', ['limit' => 50]));

        return $res->json('data.terminals') ?? [];
    }

    /** La deja en modo PDV: solo así recibe cobros desde el punto de venta. */
    public function activarTerminal(int $empresaId, ?int $sucursalId, string $terminalId, string $nombre): MercadoPagoTerminal
    {
        $terminal = collect($this->terminalesDeLaCuenta($empresaId))->firstWhere('id', $terminalId);
        if (! $terminal) {
            throw new MercadoPagoException('Esa terminal ya no aparece en tu cuenta de Mercado Pago.');
        }
        if (($terminal['operating_mode'] ?? null) !== 'PDV') {
            $this->exigirExito($this->api($empresaId, 'patch', '/terminals/v1/setup', ['terminals' => [['id' => $terminalId, 'operating_mode' => 'PDV']]]));
        }

        return MercadoPagoTerminal::updateOrCreate(['terminal_id' => $terminalId], ['sucursal_id' => $sucursalId, 'nombre' => $nombre]);
    }

    // ── Cobros ───────────────────────────────────────────────────────────────

    public function cobrar(User $user, ?int $sucursalId, string $uuid, string $terminalId, array $venta): CobroTerminal
    {
        // Reintento del mismo cobro (doble clic, red lenta): nunca se manda dos veces.
        if ($existente = CobroTerminal::where('uuid', $uuid)->first()) {
            return $existente;
        }

        $terminal = MercadoPagoTerminal::where('terminal_id', $terminalId)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))->first();
        if (! $terminal) {
            throw new MercadoPagoException('Esa terminal ya no está asignada a esta sucursal.');
        }
        $caja = RegistrarVentaService::cajaAbierta($user);
        if (! $caja) {
            throw new MercadoPagoException('Debes abrir caja antes de vender');
        }

        $this->acceso($user->empresa_id); // Falla aquí, antes de crear el cobro, si la cuenta no está conectada.

        $venta = ['tipo_pago' => 'tarjeta'] + collect($venta)->except(['uuid', 'terminal_id', 'pagos', 'fecha_venta', 'descontar_stock'])->all();
        $monto = $this->simularVenta($venta, $user, $caja, $sucursalId);
        if ($monto <= 0) {
            throw new MercadoPagoException('No hay nada que cobrar en la terminal.');
        }

        $cobro = Cache::lock("mp-terminal-{$terminalId}", 15)->block(10, function () use ($user, $sucursalId, $uuid, $terminalId, $venta, $caja, $monto) {
            $ocupada = CobroTerminal::where('terminal_id', $terminalId)->where('estado', 'pendiente')
                ->where('created_at', '>', now()->subMinutes(self::MINUTOS_ESPERA + 1))->exists();
            if ($ocupada) {
                throw new MercadoPagoException('La terminal todavía tiene un cobro en espera. Termínalo o cancélalo antes de mandar otro.');
            }

            return CobroTerminal::create([
                'sucursal_id' => $sucursalId, 'user_id' => $user->id, 'caja_id' => $caja->id, 'uuid' => $uuid,
                'terminal_id' => $terminalId, 'monto' => $monto, 'estado' => 'pendiente', 'venta_datos' => $venta,
            ]);
        });

        try {
            $res = $this->api($cobro->empresa_id, 'post', '/v1/orders', [
                'type'               => 'point',
                'external_reference' => $uuid,
                'expiration_time'    => 'PT' . self::MINUTOS_ESPERA . 'M',
                'description'        => 'Venta en punto de venta',
                'transactions'       => ['payments' => [['amount' => number_format($monto, 2, '.', '')]]],
                'config'             => ['point' => ['terminal_id' => $terminalId]],
            ], ['X-Idempotency-Key' => $uuid], reintentos: 2);
        } catch (MercadoPagoException $e) {
            // Sin respuesta: la orden pudo llegar a la terminal. Si se paga, el webhook la encuentra por la referencia.
            $cobro->update(['estado' => 'sin_respuesta', 'error' => $e->getMessage()]);

            return $cobro;
        }

        $cobro->refresh(); // El webhook pudo llegar antes que esta respuesta.
        if ($res->serverError()) {
            $cobro->update(['estado' => 'sin_respuesta', 'error' => 'Mercado Pago no respondió correctamente.']);
        } elseif ($res->failed() || ! $res->json('id')) {
            $cobro->update(['estado' => 'error', 'error' => self::mensajeError($res)]);
        } else {
            $cobro->update(['order_id' => $res->json('id'), 'payment_id' => $cobro->payment_id ?? $res->json('transactions.payments.0.id')]);
        }

        return $cobro;
    }

    /**
     * Registra la venta y la deshace: valida stock, puntos y cliente, y da el total exacto que
     * se va a cobrar ANTES de pasar la tarjeta.
     */
    private function simularVenta(array $venta, User $user, Caja $caja, ?int $sucursalId): float
    {
        DB::beginTransaction();
        try {
            return round((float) app(RegistrarVentaService::class)->registrar($venta, $user, $caja, $sucursalId)->total, 2);
        } finally {
            DB::rollBack();
        }
    }

    /** Consulta la orden y aplica su estado. */
    public function actualizar(CobroTerminal $cobro): CobroTerminal
    {
        if ($cobro->order_id) {
            $res = $this->exigirExito($this->api($cobro->empresa_id, 'get', "/v1/orders/{$cobro->order_id}"));
            $this->aplicarOrden($cobro, $res->json());
        } elseif ($cobro->estado === 'pendiente' && $cobro->created_at->lt(now()->subMinute())) {
            $cobro->update(['estado' => 'sin_respuesta', 'error' => 'No se supo si el cobro llegó a la terminal.']);
        }

        return $cobro;
    }

    public function aplicarOrden(CobroTerminal $cobro, array $orden): void
    {
        $cobro->refresh();
        $pago = $orden['transactions']['payments'][0] ?? [];
        $estado = self::ESTADOS[$orden['status'] ?? ''] ?? 'pendiente';

        // Una respuesta atrasada no regresa un cobro ya resuelto.
        $atrasada = ($estado === 'pendiente' && ! in_array($cobro->estado, ['pendiente', 'sin_respuesta'], true))
            || ($cobro->estado === 'reembolsado' && $estado === 'aprobado');
        if (! $atrasada) {
            if ($estado === 'aprobado' && $cobro->estado !== 'aprobado') {
                $cobro->error = null; // Era de la conexión, no de la venta.
            }
            $cobro->update([
                'estado'     => $estado,
                'detalle'    => $pago['status_detail'] ?? $orden['status_detail'] ?? null,
                'order_id'   => $cobro->order_id ?? $orden['id'] ?? null,
                'payment_id' => $pago['id'] ?? $cobro->payment_id,
                'tarjeta'    => $pago['payment_method']['id'] ?? $cobro->tarjeta,
            ]);
        }

        // Con error guardado no se insiste solo: el cajero decide si reintenta o devuelve el dinero.
        if ($cobro->estado === 'aprobado' && ! $cobro->venta_id && ! $cobro->error) {
            $this->registrarVenta($cobro);
        }
    }

    /** Registra la venta de un cobro aprobado. Se puede llamar varias veces: solo crea una. */
    public function registrarVenta(CobroTerminal $cobro): void
    {
        $venta = Cache::lock("mp-cobro-{$cobro->id}", 60)->block(15, fn () => $this->enNegocio($cobro, function () use ($cobro) {
            try {
                return DB::transaction(function () use ($cobro) {
                    $actual = CobroTerminal::lockForUpdate()->findOrFail($cobro->id);
                    if ($actual->venta_id || $actual->estado !== 'aprobado') {
                        return null;
                    }

                    $datos = $actual->venta_datos;
                    $datos['pagos'] = [['metodo' => 'tarjeta', 'monto' => (float) $actual->monto, 'cambio' => 0, 'referencia' => $actual->payment_id ?? $actual->order_id]];
                    $venta = app(RegistrarVentaService::class)->registrar($datos, User::findOrFail($actual->user_id), Caja::find($actual->caja_id), $actual->sucursal_id);
                    if (abs((float) $venta->total - (float) $actual->monto) > 0.01) {
                        abort(422, 'El total de la venta cambió y ya no coincide con lo cobrado.');
                    }
                    $actual->update(['venta_id' => $venta->id, 'error' => null]);

                    return $venta;
                });
            } catch (\Throwable $e) {
                $conocido = $e instanceof HttpExceptionInterface;
                if (! $conocido) {
                    report($e);
                }
                CobroTerminal::whereKey($cobro->id)->update(['error' => Str::limit($conocido ? $e->getMessage() : 'Error al guardar la venta.', 480)]);

                return null;
            }
        }));

        $cobro->refresh();
        if ($venta) {
            try {
                $this->enNegocio($cobro, fn () => VentaCompletada::dispatch($venta));
            } catch (\Throwable $e) {
                report($e); // La venta ya quedó; solo falló avisar a Mercado Libre.
            }
        }
    }

    public function reintentarVenta(CobroTerminal $cobro): void
    {
        if ($cobro->estado !== 'aprobado' || $cobro->venta_id) {
            throw new MercadoPagoException('Este cobro no tiene una venta pendiente de guardar.');
        }
        $this->registrarVenta($cobro);
    }

    public function cancelar(CobroTerminal $cobro): CobroTerminal
    {
        if ($cobro->estado !== 'pendiente') {
            return $cobro;
        }
        if (! $cobro->order_id) {
            throw new MercadoPagoException('El cobro se está enviando. Espera unos segundos y vuelve a intentar.');
        }

        $res = $this->api($cobro->empresa_id, 'post', "/v1/orders/{$cobro->order_id}/cancel", [], [
            'X-Idempotency-Key'          => (string) Str::uuid(),
            'x-allow-cancelable-status' => 'at_terminal',
        ]);
        if ($res->status() === 409) {
            $this->actualizar($cobro);
            if ($cobro->estado === 'pendiente') {
                throw new MercadoPagoException('No se pudo cancelar desde aquí. Cancélalo en la terminal.');
            }

            return $cobro;
        }
        $this->exigirExito($res);

        // 202 = la terminal aún puede terminar el pago; solo cuenta lo que diga la orden.
        return $this->actualizar($cobro);
    }

    /** Devuelve todo el dinero a la tarjeta. No cancela la venta. */
    public function devolver(CobroTerminal $cobro, bool $soloSinVenta = false): void
    {
        Cache::lock("mp-cobro-{$cobro->id}", 60)->block(15, function () use ($cobro, $soloSinVenta) {
            $cobro->refresh();
            if ($cobro->estado === 'reembolsado') {
                return;
            }
            if ($cobro->estado !== 'aprobado' || ! $cobro->order_id) {
                throw new MercadoPagoException('Este cobro no tiene dinero que devolver.');
            }
            if ($soloSinVenta && $cobro->venta_id) {
                throw new MercadoPagoException('La venta ya se guardó. Para devolver el dinero cancela la venta.');
            }

            // Pudo devolverse antes desde la terminal o la app de Mercado Pago.
            $orden = $this->exigirExito($this->api($cobro->empresa_id, 'get', "/v1/orders/{$cobro->order_id}"));
            if ($orden->json('status') !== 'refunded') {
                $this->exigirExito($this->api($cobro->empresa_id, 'post', "/v1/orders/{$cobro->order_id}/refund", [], ['X-Idempotency-Key' => (string) Str::uuid()]));
            }
            $cobro->update(['estado' => 'reembolsado']);
        });
    }

    // ── Webhook ──────────────────────────────────────────────────────────────

    /** Firma `x-signature: ts=...,v1=...` = HMAC-SHA256 del manifiesto id/request-id/ts. */
    public static function firmaValida(?string $firma, ?string $requestId, ?string $dataId): bool
    {
        $secreto = (string) config('services.mercadopago.webhook_secret');
        if ($secreto === '' || ! $firma) {
            return false;
        }

        $partes = [];
        foreach (explode(',', $firma) as $parte) {
            [$k, $v] = array_pad(explode('=', trim($parte), 2), 2, '');
            $partes[$k] = $v;
        }
        $manifiesto = ($dataId ? 'id:' . strtolower($dataId) . ';' : '')
            . ($requestId ? "request-id:{$requestId};" : '')
            . 'ts:' . ($partes['ts'] ?? '') . ';';

        return hash_equals(hash_hmac('sha256', $manifiesto, $secreto), (string) ($partes['v1'] ?? ''));
    }

    /** El aviso solo dice qué orden cambió; el estado siempre se consulta a Mercado Pago. */
    public function procesarAviso(string $orderId, ?string $referencia): void
    {
        $cobro = CobroTerminal::withoutGlobalScopes()->where('order_id', $orderId)->first()
            ?? ($referencia ? CobroTerminal::withoutGlobalScopes()->whereNull('order_id')->where('uuid', $referencia)->first() : null);
        if (! $cobro) {
            return;
        }

        $this->enNegocio($cobro, function () use ($cobro, $orderId) {
            $orden = $this->exigirExito($this->api($cobro->empresa_id, 'get', '/v1/orders/' . rawurlencode($orderId)))->json();
            if (($orden['external_reference'] ?? null) === $cobro->uuid) {
                $this->aplicarOrden($cobro, $orden);
            }
        });
    }

    /** Ejecuta con el negocio y la sucursal del cobro (webhook y tareas programadas no tienen sesión). */
    public function enNegocio(CobroTerminal $cobro, callable $fn): mixed
    {
        $antes = collect(['tenant_id', 'sucursal_id'])->mapWithKeys(fn ($k) => [$k => app()->bound($k) ? app($k) : null]);
        $poner = fn ($k, $v) => $v ? app()->instance($k, $v) : app()->forgetInstance($k);
        $poner('tenant_id', $cobro->empresa_id);
        $poner('sucursal_id', $cobro->sucursal_id);
        try {
            return $fn();
        } finally {
            $antes->each(fn ($v, $k) => $poner($k, $v));
        }
    }

    // ── HTTP ─────────────────────────────────────────────────────────────────

    private function exigirSinPendientes(): void
    {
        $hay = CobroTerminal::where(fn ($q) => $q
            ->where(fn ($p) => $p->where('estado', 'pendiente')->where('created_at', '>', now()->subDay()))
            ->orWhere(fn ($p) => $p->where('estado', 'aprobado')->whereNull('venta_id')))->exists();
        if ($hay) {
            throw new MercadoPagoException('Hay cobros sin terminar. Resuélvelos antes de cambiar la cuenta.');
        }
    }

    private function acceso(int $empresaId): MercadoPagoConfig
    {
        $config = MercadoPagoConfig::withoutGlobalScopes()->where('empresa_id', $empresaId)->first();
        if (! $config) {
            throw new MercadoPagoException('Conecta tu cuenta de Mercado Pago en Configuración.');
        }

        return $config->token_expires_at?->isPast() ? $this->renovar($config) : $config;
    }

    private function api(int $empresaId, string $metodo, string $ruta, array $datos = [], array $headers = [], int $reintentos = 1): Response
    {
        $config = $this->acceso($empresaId);
        $req = Http::baseUrl(self::API)->withToken($config->access_token)->withHeaders($headers)->acceptJson()->connectTimeout(5)->timeout(15);
        for ($i = 1; ; $i++) {
            try {
                return match (true) {
                    $metodo === 'get' => $req->get($ruta, $datos ?: null),
                    $datos === []     => $req->send(strtoupper($metodo), $ruta, ['headers' => ['Content-Type' => 'application/json']]),
                    default           => $req->{$metodo}($ruta, $datos),
                };
            } catch (ConnectionException) {
                if ($i >= $reintentos) {
                    throw new MercadoPagoException('Mercado Pago no respondió. Revisa tu internet.');
                }
            }
        }
    }

    private function exigirExito(Response $res): Response
    {
        if ($res->failed()) {
            throw new MercadoPagoException(self::mensajeError($res));
        }

        return $res;
    }

    private static function mensajeError(Response $res): string
    {
        $detalle = $res->json('errors.0.message') ?? $res->json('message');
        Log::warning('mercadopago.error', ['status' => $res->status(), 'code' => $res->json('errors.0.code') ?? $res->json('error'), 'message' => $detalle]);

        return match (true) {
            in_array($res->status(), [401, 403], true) => 'Mercado Pago no aceptó el acceso a la cuenta. Vuelve a conectarla en Configuración.',
            $res->status() === 429 => 'Mercado Pago recibió demasiadas solicitudes. Espera un momento.',
            $res->serverError()    => 'Mercado Pago tiene un problema temporal. Intenta en un momento.',
            default                => 'Mercado Pago rechazó la operación' . (is_string($detalle) && $detalle !== '' ? ': ' . Str::limit($detalle, 200) : '.'),
        };
    }
}
