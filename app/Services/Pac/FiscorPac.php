<?php

namespace App\Services\Pac;

use App\Models\Empresa;
use App\Models\SuperAdminConfig;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Fiscor (antes FiscalOne): API privada de integración v1, contrato 1.2.
 * Mismo cliente que usa ZAPPIO (nexora/apps/api/app/Billing/Fiscal/FiscalOneClient.php).
 *
 * Dos usos:
 * - Sin empresa: facturas de EventPOS (superadmin): suscripciones, recargas y manuales.
 *   Un concepto por cargo con la clave SAT de la integración; EventPOS manda el correo.
 * - Con empresa: ventas del POS de un negocio con SU cuenta de Fiscor (contrato 1.2):
 *   clave SAT/unidad/IVA por partida, público en general, personas morales, cancelación.
 *   Fiscor manda el correo con XML y PDF al timbrar.
 * EventPOS no timbra: registra una "emisión" en Fiscor y Fiscor timbra en segundo plano.
 *
 * - API key por ambiente: fo_{test|live}_{12 hex}_{secreto}. Ligada a un emisor, una cuenta
 *   y un ambiente; la crea el dueño en Fiscor. Se pega en superadmin (Config fiscal → PAC →
 *   Fiscor) y se guarda cifrada en `superadmin_config` (`fiscor_{ambiente}_token`). El ambiente
 *   sale del prefijo de la key. FISCOR_TEST_TOKEN / FISCOR_LIVE_TOKEN del .env quedan como respaldo.
 * - Fiscor solo acepta las IP de su allowlist (IPv4): la del servidor de EventPOS.
 * - `external_reference` (id del pago) es la identidad: nunca hay dos CFDI para la misma.
 *   `Idempotency-Key` se deriva del cuerpo, así un reintento tras timeout es idéntico.
 * - Solo PUE y MXN: ventas a crédito (PPD) no se facturan por aquí.
 * - Corregir una emisión rechazada es POST /invoices/{id}/retry, nunca un POST nuevo
 *   (la referencia ya existe: 409 DUPLICATE_REFERENCE).
 * - `pac_id` = "{ambiente}:{emission_id}", para descargar con el token correcto
 *   aunque después cambie el ambiente.
 */
class FiscorPac implements PacContract
{
    public const KEY = 'fiscor';

    /** Estado local de una emisión registrada que Fiscor aún no termina de timbrar. */
    public const EN_PROCESO = 'en_proceso';

    private const TOKEN_RE = '/^fo_(test|live)_[0-9a-f]{12}_[A-Za-z0-9]{20,}$/';

    /** Llave de `superadmin_config` donde vive la API key cifrada de cada ambiente. */
    public const CONFIG_TOKEN = 'fiscor_%s_token';

    /** API key a probar antes de guardarla (conectar desde el panel). */
    private ?string $tokenAProbar = null;

    /**
     * Sin empresa: Fiscor de EventPOS (superadmin). Con empresa: la cuenta de Fiscor del
     * negocio (`empresas.fiscor_token`); el ambiente sale del prefijo de su API key.
     */
    public function __construct(private ?Empresa $empresa = null) {}

    /** Segundos que crearFactura() espera el timbrado antes de dejarlo "en proceso". */
    private int $esperaMaxima = 25;

    public function key(): string
    {
        return self::KEY;
    }

    public function configurado(string $ambiente): bool
    {
        $token = $this->token($ambiente);

        return trim((string) config('services.fiscor.url')) !== ''
            && $token !== null
            && preg_match(self::TOKEN_RE, $token, $m) === 1
            && $m[1] === $ambiente;
    }

    /** De dónde sale la API key del ambiente: 'panel' (pegada en superadmin), 'env' o null. */
    public function origenToken(string $ambiente): ?string
    {
        if ($this->empresa) {
            return $this->tokenGuardado($ambiente) !== null ? 'panel' : null;
        }
        if ($this->tokenGuardado($ambiente) !== null) {
            return 'panel';
        }

        return $this->tokenEnv($ambiente) !== null ? 'env' : null;
    }

    /**
     * Valida una API key contra Fiscor (GET /me) SIN guardarla.
     *
     * @return array{ambiente: string, me: array}
     */
    public function probarToken(string $token): array
    {
        $token = trim($token);
        if (preg_match(self::TOKEN_RE, $token, $m) !== 1) {
            throw new RuntimeException('Esa no parece una API key de Fiscor. Debe empezar con fo_test_ o fo_live_ (cópiala completa).');
        }

        $this->tokenAProbar = $token;
        try {
            return ['ambiente' => $m[1], 'me' => $this->me($m[1])];
        } finally {
            $this->tokenAProbar = null;
        }
    }

    /** Prueba la API key y, si Fiscor la acepta, la guarda cifrada. Devuelve el ambiente. */
    public function conectar(string $token): array
    {
        $r = $this->probarToken($token);
        if ($this->empresa) {
            // Un negocio tiene una sola API key (la de su ambiente); el cast `encrypted` la cifra.
            $this->empresa->forceFill(['fiscor_token' => trim($token)])->save();
        } else {
            SuperAdminConfig::set(sprintf(self::CONFIG_TOKEN, $r['ambiente']), Crypt::encryptString(trim($token)));
        }

        return $r;
    }

    public function desconectar(string $ambiente): void
    {
        if ($this->empresa) {
            $this->empresa->forceFill(['fiscor_token' => null])->save();

            return;
        }
        SuperAdminConfig::query()->where('key', sprintf(self::CONFIG_TOKEN, $ambiente))->delete();
    }

    /** Ambiente de la API key del negocio (test|live), o null si no ha conectado. */
    public function ambienteEmpresa(): ?string
    {
        $t = $this->empresa?->fiscor_token;

        return is_string($t) && preg_match(self::TOKEN_RE, $t, $m) === 1 ? $m[1] : null;
    }

    /** GET /me — integración, emisor (RFC enmascarado), cuenta y saldo. */
    public function me(string $ambiente): array
    {
        return $this->json($this->send($ambiente, 'get', '/me'), [200]);
    }

    public function setup(array $ctx): array
    {
        $this->me($this->ambiente($ctx));

        return ['org_id' => null];
    }

    public function subirCsd(array $ctx, string $cerBase64, string $keyBase64, string $password): void
    {
        throw new RuntimeException('Con Fiscor el CSD se administra en tu cuenta de Fiscor; aquí no se sube.');
    }

    public function crearFactura(array $ctx, array $invoice): array
    {
        if ($this->empresa) {
            return $this->crearFacturaVenta($invoice);
        }

        $ambiente = $this->ambiente($ctx);
        $body = $this->cuerpo($ambiente, $invoice);
        $llave = $this->idempotencyKey($body);

        $emision = $this->json(
            $this->send($ambiente, 'post', '/invoices', $body, ['Idempotency-Key' => $llave], reintentarSinRespuesta: true),
            [200, 202],
        );

        return $this->resultado($ambiente, $this->esperar($ambiente, $emision));
    }

    /**
     * Venta del POS con la cuenta de Fiscor del negocio (contrato 1.2).
     * Si la venta ya tenía una emisión rechazada (mismo cuerpo → respuesta repetida, o
     * datos corregidos → DUPLICATE_REFERENCE), se corrige con /retry: nunca otro CFDI.
     */
    private function crearFacturaVenta(array $invoice): array
    {
        $ambiente = $this->ambiente([]);
        $me = $this->capacidades($ambiente);
        $body = $this->cuerpoVenta($ambiente, $invoice, $me['capabilities'] ?? []);

        $r = $this->send($ambiente, 'post', '/invoices', $body, ['Idempotency-Key' => $this->idempotencyKey($body)], reintentarSinRespuesta: true);
        $previa = $r->header('Idempotent-Replayed') === 'true';

        if ($r->status() === 409 && $r->json('error.code') === 'DUPLICATE_REFERENCE') {
            $id = (string) ($r->json('error.emission_id') ?? '');
            if ($id === '') {
                throw new RuntimeException($this->mensaje($r));
            }
            $emision = $this->json($this->send($ambiente, 'get', '/invoices/'.rawurlencode($id)), [200]);
            $previa = true;
        } else {
            $emision = $this->esperar($ambiente, $this->json($r, [200, 202]));
        }

        if ($previa && ($emision['status'] ?? null) === 'failed' && ! empty($emision['error']['correctable'])) {
            $emision = $this->esperar($ambiente, $this->reintentar($ambiente, $emision, $body['receiver']));
        } elseif ($previa) {
            $emision = $this->esperar($ambiente, $emision);
        }

        return $this->resultado($ambiente, $emision);
    }

    /** POST /invoices/{id}/retry con el receptor actual (corregido o igual). */
    private function reintentar(string $ambiente, array $emision, array $receiver): array
    {
        $cuerpo = empty($receiver['public']) ? ['receiver' => $receiver] : [];
        // Llave nueva por corrección, estable ante un timeout de esta misma corrección.
        $llave = $this->idempotencyKey(['retry' => $emision['id'], 'attempts' => $emision['attempts'] ?? 0, 'body' => $cuerpo]);

        return $this->json(
            $this->send($ambiente, 'post', '/invoices/'.rawurlencode((string) $emision['id']).'/retry', $cuerpo, ['Idempotency-Key' => $llave], reintentarSinRespuesta: true),
            [200, 202],
        );
    }

    /**
     * GET /me del negocio, cacheado 10 min. Exige contrato 1.2 (ventas del POS).
     */
    public function capacidades(string $ambiente): array
    {
        $cacheKey = 'fiscor_me_'.($this->empresa?->id ?? 'eventpos').'_'.$ambiente.'_'.substr(sha1((string) $this->token($ambiente)), 0, 12);
        $me = Cache::remember($cacheKey, 600, fn () => $this->me($ambiente));

        if (($me['contract'] ?? null) !== '1.2') {
            Cache::forget($cacheKey);
            throw new RuntimeException('Tu cuenta de Fiscor todavía no permite facturar ventas por API (requiere la versión 1.2). Contacta a soporte de Fiscor.');
        }

        return $me;
    }

    /**
     * Estado actual de una emisión (para `fiscor:sync`).
     *
     * `fiscal` = estado fiscal del CFDI en 1.2 (active|cancel_pending|cancelled) o null.
     *
     * @return array{status: string, uuid: ?string, xml: ?string, error: ?string, fiscal: ?string}
     */
    public function estado(string $pacId, bool $conXml = true): array
    {
        [$ambiente, $id] = $this->partes($pacId);
        $emision = $this->json($this->send($ambiente, 'get', '/invoices/'.rawurlencode($id)), [200]);
        $fiscal = $emision['invoice']['status'] ?? null;

        try {
            $r = $this->resultado($ambiente, $emision, $conXml);
        } catch (RuntimeException $e) {
            return ['status' => 'error', 'uuid' => null, 'xml' => null, 'error' => $e->getMessage(), 'fiscal' => $fiscal];
        }

        return ['status' => $r['status'], 'uuid' => $r['uuid'], 'xml' => $r['xml'], 'error' => null, 'fiscal' => $fiscal];
    }

    public function descargarXml(array $ctx, string $pacId): string
    {
        return $this->documento($pacId, 'xml');
    }

    public function descargarPdf(array $ctx, string $pacId): string
    {
        return $this->documento($pacId, 'pdf');
    }

    /**
     * POST /invoices/{id}/cancel. Devuelve ['status' => 'cancelled'|'cancel_pending'].
     * Misma llave para la misma solicitud: repetirla no cancela dos veces.
     */
    public function cancelarFactura(array $ctx, string $pacId, string $motivo, ?string $uuidRelacionado): array
    {
        [$ambiente, $id] = $this->partes($pacId);
        if (! in_array($motivo, ['01', '02', '03', '04'], true)) {
            throw new RuntimeException('Motivo de cancelación inválido.');
        }
        if ($motivo === '01' && ! $uuidRelacionado) {
            throw new RuntimeException('El motivo 01 requiere el UUID de la factura que sustituye a esta.');
        }

        $cuerpo = array_filter(['reason' => $motivo, 'replacement_uuid' => $motivo === '01' ? $uuidRelacionado : null]);
        $r = $this->send($ambiente, 'post', '/invoices/'.rawurlencode($id).'/cancel', $cuerpo,
            ['Idempotency-Key' => $this->idempotencyKey(['cancel' => $id, 'body' => $cuerpo])], reintentarSinRespuesta: true);

        $codigo = $r->json('error.code');
        if ($r->status() === 409 && $codigo === 'ALREADY_CANCELLED') {
            return ['status' => 'cancelled'];
        }
        if ($r->status() === 409 && $codigo === 'CANCEL_IN_PROGRESS') {
            return ['status' => 'cancel_pending'];
        }
        $data = $this->json($r, [200, 202]);

        return match ($data['result'] ?? null) {
            'cancelled' => ['status' => 'cancelled'],
            'cancel_pending' => ['status' => 'cancel_pending'],
            default => throw new RuntimeException('El SAT no aceptó la cancelación: la factura sigue vigente.'),
        };
    }

    /** POST /invoices/{id}/email — Fiscor reenvía XML y PDF. */
    public function enviarCorreo(string $pacId, string $email): void
    {
        [$ambiente, $id] = $this->partes($pacId);
        $this->json($this->send($ambiente, 'post', '/invoices/'.rawurlencode($id).'/email', ['to' => $email],
            ['Idempotency-Key' => (string) Str::uuid()], reintentarSinRespuesta: true), [200, 202]);
    }

    public function test(array $ctx): bool
    {
        $this->me($this->ambiente($ctx));

        return true;
    }

    /** Solo para pruebas: no esperar el timbrado. */
    public function sinEspera(): self
    {
        $this->esperaMaxima = 0;

        return $this;
    }

    // ── Construcción de la emisión ──────────────────────────────────────────

    private function cuerpo(string $ambiente, array $invoice): array
    {
        $referencia = trim((string) ($invoice['referencia'] ?? ''));
        if ($referencia === '' || str_contains($referencia, '|')) {
            throw new RuntimeException('Fiscor necesita una referencia única del pago para emitir el CFDI.');
        }

        $receptor = $invoice['receptor'] ?? [];
        $rfc = strtoupper(trim((string) ($receptor['rfc'] ?? '')));
        if (! empty($receptor['es_publico']) || $rfc === 'XAXX010101000') {
            throw new RuntimeException('La API de Fiscor no factura a público en general: emite esta factura desde Fiscor.');
        }
        if (($invoice['metodo_pago'] ?? 'PUE') !== 'PUE') {
            throw new RuntimeException('La API de Fiscor solo admite método de pago PUE.');
        }

        $nombre = (new CfdiExpressPac())->razonSocialCfdi((string) ($receptor['nombre'] ?? ''), $rfc);
        $receiver = array_filter([
            'rfc'         => $rfc,
            'legal_name'  => mb_strtoupper(trim($nombre)),
            'tax_regime'  => (string) ($receptor['regimen_fiscal'] ?? ''),
            'postal_code' => $rfc === 'XEXX010101000' ? null : (string) ($receptor['codigo_postal'] ?? ''),
            'cfdi_use'    => (string) ($receptor['uso_cfdi'] ?? ''),
        ], fn ($v) => $v !== null);

        $items = [];
        foreach ($invoice['items'] ?? [] as $item) {
            $cantidad = (float) ($item['cantidad'] ?? 1);
            $total = round((float) $item['precio_con_iva'] * $cantidad, 2);
            if ($total <= 0) {
                continue;
            }
            $descripcion = trim((string) $item['descripcion']);
            if ($cantidad != 1) {
                $descripcion .= ' (x'.rtrim(rtrim(number_format($cantidad, 3, '.', ''), '0'), '.').')';
            }
            // total_with_tax: cada concepto lleva lo cobrado con IVA y cantidad "1".
            $items[] = ['description' => mb_substr($descripcion, 0, 1000), 'quantity' => '1', 'total' => number_format($total, 2, '.', '')];
        }
        if ($items === []) {
            throw new RuntimeException('La factura no tiene importe a facturar.');
        }

        $body = [
            'environment'        => $ambiente,
            'external_reference' => $referencia,
            'receiver'           => $receiver,
            'payment'            => [
                'method'   => 'PUE',
                'form'     => (string) ($invoice['forma_pago'] ?? '03'),
                'currency' => 'MXN',
                'paid_at'  => (string) ($invoice['fecha_pago'] ?? now()->toIso8601String()),
            ],
            'pricing_mode'       => 'total_with_tax',
            'items'              => $items,
            // EventPOS manda su propio correo con el PDF; Fiscor no lo envía.
            'send_email'         => false,
        ];

        return $body;
    }

    /** Cuerpo 1.2 para una venta del POS. */
    private function cuerpoVenta(string $ambiente, array $invoice, array $cap): array
    {
        $referencia = trim((string) ($invoice['referencia_externa'] ?? $invoice['referencia'] ?? ''));
        if ($referencia === '' || str_contains($referencia, '|')) {
            throw new RuntimeException('La venta no tiene una referencia válida para Fiscor.');
        }

        $forma = (string) ($invoice['forma_pago'] ?? '');
        if (($invoice['metodo_pago'] ?? 'PUE') !== 'PUE' || $forma === '' || $forma === '99') {
            throw new RuntimeException('Con Fiscor solo se facturan ventas ya pagadas (efectivo, tarjeta o transferencia). Las ventas a crédito todavía no se pueden facturar.');
        }

        $receptor = $invoice['receptor'] ?? [];
        $rfc = strtoupper(trim((string) ($receptor['rfc'] ?? '')));
        $publico = ! empty($receptor['es_publico']) || $rfc === '' || $rfc === 'XAXX010101000';

        if ($publico) {
            if (empty($cap['public_receiver']['enabled'])) {
                throw new RuntimeException('Tu cuenta de Fiscor no tiene habilitada la factura a público en general. Actívala en Fiscor o captura los datos fiscales del cliente.');
            }
            // Sin `global`: Fiscor usa el periodo correcto (diario o, en RESICO, mensual).
            $receiver = ['public' => true];
        } else {
            if (strlen($rfc) === 12 && empty($cap['moral_receivers'])) {
                throw new RuntimeException('Tu cuenta de Fiscor no tiene habilitado facturar a empresas (personas morales). Actívalo en Fiscor.');
            }
            if ($rfc === 'XEXX010101000' && empty($cap['foreign_receivers'])) {
                throw new RuntimeException('Tu cuenta de Fiscor no tiene habilitado facturar a extranjeros. Actívalo en Fiscor.');
            }
            $receiver = array_filter([
                'rfc'         => $rfc,
                // Fiscor quita el régimen de capital (S.A. de C.V.) como exige el SAT.
                'legal_name'  => mb_strtoupper(trim((string) ($receptor['nombre'] ?? ''))),
                'tax_regime'  => (string) ($receptor['regimen_fiscal'] ?? ''),
                'postal_code' => $rfc === 'XEXX010101000' ? null : (string) ($receptor['codigo_postal'] ?? ''),
                'cfdi_use'    => (string) ($receptor['uso_cfdi'] ?? ''),
            ], fn ($v) => $v !== null);
        }

        $iva = $this->tasaIva((float) ($invoice['tasa_iva'] ?? 0.16));
        $items = [];
        foreach ($invoice['items'] ?? [] as $item) {
            $cantidad = (float) ($item['cantidad'] ?? 1);
            $total = round((float) ($item['importe'] ?? ((float) $item['precio_con_iva'] * $cantidad)), 2);
            if ($total <= 0 || $cantidad <= 0) {
                continue;
            }
            $concepto = [
                'description' => mb_substr(trim((string) $item['descripcion']) ?: 'Venta', 0, 1000),
                'quantity'    => $this->decimal($cantidad, 6),
                'total'       => number_format($total, 2, '.', ''),
                'vat_rate'    => $iva,
            ];
            if (! $publico) {
                // Producto sin clave propia (default 01010101 / H87): se usa la que el negocio
                // configuró en su key de Fiscor, que conoce su giro mejor que el default.
                $clave = (string) ($item['clave_sat'] ?? '');
                if (preg_match('/^\d{8}$/', $clave) && $clave !== '01010101') {
                    $concepto['product_code'] = $clave;
                }
                $unidad = strtoupper((string) ($item['clave_unidad'] ?? ''));
                if (preg_match('/^[A-Z0-9]{1,3}$/', $unidad) && $unidad !== 'H87') {
                    $concepto['unit_code'] = $unidad;
                }
                $sku = trim(str_replace('|', '', (string) ($item['codigo'] ?? '')));
                if ($sku !== '') {
                    $concepto['sku'] = mb_substr($sku, 0, 100);
                }
            }
            $items[] = $concepto;
        }
        if ($items === []) {
            throw new RuntimeException('La venta no tiene importe a facturar.');
        }
        if (count($items) > 50) {
            throw new RuntimeException('Fiscor admite hasta 50 conceptos por factura y esta venta tiene '.count($items).'.');
        }

        $body = [
            'environment'        => $ambiente,
            'external_reference' => $referencia,
            'receiver'           => $receiver,
            'payment'            => [
                'method'   => 'PUE',
                'form'     => $forma,
                'currency' => 'MXN',
                'paid_at'  => (string) ($invoice['fecha_pago'] ?? now()->toIso8601String()),
            ],
            'pricing_mode'       => 'total_with_tax',
            'items'              => $items,
        ];

        // Fiscor manda el CFDI (XML + PDF) al correo del cliente al timbrar.
        $email = trim((string) ($invoice['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $body['email'] = $email;
            $body['send_email'] = true;
        } else {
            $body['send_email'] = false;
        }

        return $body;
    }

    private function tasaIva(float $tasa): string
    {
        return match (true) {
            abs($tasa - 0.16) < 0.001 => '0.16',
            abs($tasa - 0.08) < 0.001 => '0.08',
            $tasa <= 0 => '0',
            default => throw new RuntimeException('Fiscor solo acepta IVA de 16 %, 8 % o 0 %.'),
        };
    }

    private function decimal(float $n, int $decimales): string
    {
        return rtrim(rtrim(number_format($n, $decimales, '.', ''), '0'), '.') ?: '0';
    }

    /** Misma emisión → misma llave: reintentar tras un timeout no crea otra. */
    private function idempotencyKey(array $body): string
    {
        $h = sha1(json_encode($body));

        return sprintf('%s-%s-5%s-a%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12));
    }

    // ── Seguimiento de la emisión ───────────────────────────────────────────

    /** Polling recomendado por Fiscor: 2 s, 2 s, 4 s, 8 s… hasta $esperaMaxima. */
    private function esperar(string $ambiente, array $emision): array
    {
        $pausas = [2, 2, 4, 8, 8];
        $esperado = 0;
        foreach ($pausas as $pausa) {
            if (! in_array($emision['status'] ?? null, ['queued', 'stamping'], true) || $esperado + $pausa > $this->esperaMaxima) {
                break;
            }
            Sleep::for($pausa)->seconds();
            $esperado += $pausa;
            $emision = $this->json($this->send($ambiente, 'get', '/invoices/'.rawurlencode((string) $emision['id'])), [200]);
        }

        return $emision;
    }

    /** @return array{uuid: ?string, pac_id: string, xml: ?string, status: string, total: ?string, retenido: ?string} */
    private function resultado(string $ambiente, array $emision, bool $conXml = true): array
    {
        $pacId = $ambiente.':'.$emision['id'];
        $status = $emision['status'] ?? null;
        $uuid = $emision['invoice']['uuid'] ?? null;

        // stamped, o needs_review por TOTALS_MISMATCH: el CFDI existe y es válido.
        if ($uuid && in_array($status, ['stamped', 'needs_review'], true)) {
            return [
                'uuid'     => $uuid,
                'pac_id'   => $pacId,
                'xml'      => $conXml ? $this->documentoSiListo($ambiente, (string) $emision['id']) : null,
                'status'   => 'timbrado',
                'total'    => $emision['invoice']['total'] ?? null,
                'retenido' => $emision['invoice']['retained'] ?? null,
            ];
        }

        if ($status === 'failed') {
            $e = $emision['error'] ?? [];
            throw new RuntimeException($this->mensajeEmision((string) ($e['code'] ?? ''), (string) ($e['message'] ?? '')));
        }

        // queued, stamping o needs_review (RECONCILIATION_REQUIRED): Fiscor lo termina solo.
        return ['uuid' => null, 'pac_id' => $pacId, 'xml' => null, 'status' => self::EN_PROCESO, 'total' => null, 'retenido' => null];
    }

    private function documentoSiListo(string $ambiente, string $id): ?string
    {
        try {
            $r = $this->send($ambiente, 'get', '/invoices/'.rawurlencode($id).'/xml');

            return $r->status() === 200 ? $r->body() : null;
        } catch (RuntimeException) {
            return null;
        }
    }

    /** PDF/XML archivado en Fiscor. Justo después de timbrar puede tardar (409 DOCUMENT_NOT_READY). */
    private function documento(string $pacId, string $formato): string
    {
        [$ambiente, $id] = $this->partes($pacId);
        $esperado = 0;
        while (true) {
            $r = $this->send($ambiente, 'get', '/invoices/'.rawurlencode($id).'/'.$formato);
            if ($r->status() === 200) {
                return $r->body();
            }
            $codigo = $r->json('error.code');
            if ($r->status() === 409 && in_array($codigo, ['DOCUMENT_NOT_READY', 'NO_CFDI'], true) && $esperado < 20) {
                $pausa = min(10, max(2, (int) ($r->header('Retry-After') ?: 5)));
                Sleep::for($pausa)->seconds();
                $esperado += $pausa;

                continue;
            }
            if ($r->status() === 409 && in_array($codigo, ['DOCUMENT_NOT_READY', 'NO_CFDI'], true)) {
                throw new RuntimeException('Fiscor aún está generando el '.strtoupper($formato).'. Intenta de nuevo en un minuto.');
            }

            throw new RuntimeException($this->mensaje($r));
        }
    }

    // ── HTTP ────────────────────────────────────────────────────────────────

    private function send(string $ambiente, string $metodo, string $ruta, array $datos = [], array $headers = [], bool $reintentarSinRespuesta = false): Response
    {
        if (! $this->configurado($ambiente)) {
            $nombre = $ambiente === 'live' ? 'Producción' : 'Pruebas';
            throw new RuntimeException($this->empresa
                ? 'Conecta tu cuenta de Fiscor: pega tu API key en Configuración → Facturación.'
                : "Fiscor no está conectado en {$nombre}: pega tu API key (fo_{$ambiente}_…) en Config fiscal → PAC → Fiscor.");
        }

        $req = $this->http($ambiente)->withHeaders($headers);
        if ($reintentarSinRespuesta) {
            // Sin respuesta no se sabe nada: repetir idéntico (misma llave y cuerpo) es seguro.
            $req = $req->retry(2, 1000, fn ($e) => $e instanceof ConnectionException, throw: false);
        }

        try {
            return $metodo === 'get' ? $req->get($ruta, $datos ?: null) : $req->post($ruta, $datos);
        } catch (ConnectionException $e) {
            Log::warning('fiscor.unreachable', ['ruta' => preg_replace('/[0-9a-z]{26}/', '{id}', $ruta)]);

            throw new RuntimeException('No se pudo conectar con Fiscor. Intenta de nuevo en unos minutos.');
        }
    }

    private function http(string $ambiente): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.fiscor.url'), '/').'/api/v1')
            ->withToken((string) $this->token($ambiente))
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.fiscor.timeout', 20))
            ->connectTimeout(10)
            ->withoutRedirecting()
            ->withOptions(['force_ip_resolve' => 'v4']);
    }

    private function json(Response $r, array $esperados): array
    {
        if (! in_array($r->status(), $esperados, true)) {
            throw new RuntimeException($this->mensaje($r));
        }
        $data = $r->json();
        if (! is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Fiscor respondió algo inesperado (HTTP '.$r->status().').');
        }

        return $data;
    }

    private function mensaje(Response $r): string
    {
        $e = $r->json('error');
        if ($r->status() === 404 && ! is_array($e)) {
            return 'Fiscor no reconoce esta conexión: revisa que la IP del servidor esté en la allowlist de la integración y que el token sea el correcto.';
        }
        if (! is_array($e)) {
            return 'Fiscor no respondió correctamente (HTTP '.$r->status().').';
        }

        $codigo = (string) ($e['code'] ?? '');
        $sub = collect($e['errors'] ?? [])->pluck('code')->filter()->all();
        $ref = isset($e['request_id']) ? " [{$e['request_id']}]" : '';

        if ($codigo === 'INSUFFICIENT_CREDITS' && ! $this->empresa) {
            Log::critical('fiscor.sin_saldo', ['request_id' => $e['request_id'] ?? null]);
        }

        $msg = match (true) {
            $codigo === 'RECEIVER_MORAL_NOT_SUPPORTED' || in_array('RECEIVER_MORAL_NOT_SUPPORTED', $sub, true) => 'Tu cuenta de Fiscor no tiene habilitado facturar a empresas (personas morales). Actívalo en Fiscor o emite esta factura desde Fiscor.',
            $codigo === 'GLOBAL_PERIOD_INVALID' => 'Fiscor no aceptó el periodo de la factura a público en general (puede estar cerrado). Revísalo en Fiscor.',
            $codigo === 'PUBLIC_RECEIVER_BORDER_VAT' => 'No se puede facturar a público en general con IVA de 8 % (zona fronteriza).',
            $codigo === 'RETENTION_NEEDS_TAX_OBJECT' => 'Un concepto con retención debe ser objeto de impuesto: revisa la configuración de tu key en Fiscor.',
            $codigo === 'AMOUNT_NOT_REPRESENTABLE' => 'Fiscor no pudo cuadrar el total con esas cantidades. Prueba facturar la venta en un solo concepto desde Fiscor.',
            $codigo === 'SCOPE_MISSING' => 'Tu API key de Fiscor no tiene permiso para esta acción. Crea una key con ese permiso en Fiscor.',
            in_array($codigo, ['CANCEL_REJECTED', 'CANCEL_FAILED'], true) => 'El SAT no aceptó la cancelación: la factura sigue vigente. '.((string) ($e['message'] ?? '')),
            $codigo === 'NOT_CANCELLABLE' => 'Esta factura ya no se puede cancelar.',
            $codigo === 'REPLACEMENT_UUID_INVALID' => 'El UUID de la factura que sustituye no es válido o no es de este emisor.',
            $codigo === 'NO_CFDI' => 'Fiscor todavía no termina de timbrar esta factura.',
            in_array('RECEIVER_GENERIC_RFC', $sub, true) => 'Fiscor no factura RFC genéricos por API: emite esta factura desde tu cuenta de Fiscor.',
            $codigo === 'RECEIVER_INVALID' => 'Datos fiscales del receptor inválidos: '.collect($e['errors'] ?? [])->pluck('message')->filter()->implode(' '),
            $codigo === 'INSUFFICIENT_CREDITS' => 'Tu cuenta de Fiscor no tiene saldo (timbres o créditos de cancelación). Recarga en Fiscor y vuelve a intentar.',
            $codigo === 'PAYMENT_FORM_NOT_ALLOWED' => 'La forma de pago no está permitida en la integración de Fiscor'.(! empty($e['allowed']) ? ' (permitidas: '.implode(', ', (array) $e['allowed']).')' : '').'.',
            in_array($codigo, ['UNAUTHENTICATED', 'TOKEN_REVOKED'], true) => $this->empresa
                ? 'Tu API key de Fiscor ya no es válida o fue revocada. Pega una nueva en Configuración → Facturación.'
                : 'El token de Fiscor no es válido o fue revocado.',
            $codigo === 'ENVIRONMENT_MISMATCH' => 'El token de Fiscor es de otro ambiente (test/live).',
            $codigo === 'DUPLICATE_REFERENCE' => 'Esta venta ya tiene una factura en Fiscor; revísala en Fiscor.',
            $codigo === 'AMOUNT_LIMIT_EXCEEDED' => 'El total supera el máximo por factura de la integración de Fiscor.',
            in_array($codigo, ['RATE_LIMITED', 'DAILY_LIMIT_REACHED', 'BUSY', 'SERVICE_UNAVAILABLE'], true) => 'Fiscor está ocupado o llegó a su límite. Intenta de nuevo en unos minutos.',
            default => 'Fiscor: '.((string) ($e['message'] ?? $codigo)),
        };

        return $msg.$ref;
    }

    private function mensajeEmision(string $codigo, string $mensaje): string
    {
        return match ($codigo) {
            'STAMP_REJECTED', 'RECEIVER_INVALID' => 'El SAT rechazó el CFDI: '.($mensaje ?: 'revisa los datos fiscales del receptor.'),
            'INSUFFICIENT_CREDITS' => 'Tu cuenta de Fiscor no tiene saldo para timbrar.',
            'PROVIDER_UNAVAILABLE', 'PROCESSING_ERROR', 'ISSUER_NOT_READY' => 'Fiscor no pudo timbrar por ahora. Reinténtalo desde Fiscor en unos minutos.',
            default => 'Fiscor no timbró el CFDI: '.($mensaje ?: $codigo),
        };
    }

    // ── Utilidades ──────────────────────────────────────────────────────────

    private function ambiente(array $ctx): string
    {
        if ($this->empresa) {
            return $this->ambienteEmpresa() ?? 'test';
        }

        return ($ctx['ambiente'] ?? 'test') === 'live' ? 'live' : 'test';
    }

    private function token(string $ambiente): ?string
    {
        if ($this->tokenAProbar !== null) {
            return $this->tokenAProbar;
        }
        // Un negocio solo usa SU key: nunca caer al Fiscor de EventPOS ni al .env.
        if ($this->empresa) {
            return $this->tokenGuardado($ambiente);
        }

        return $this->tokenGuardado($ambiente) ?? $this->tokenEnv($ambiente);
    }

    private function tokenGuardado(string $ambiente): ?string
    {
        if ($this->empresa) {
            try {
                $t = $this->empresa->fiscor_token;
            } catch (DecryptException) {
                Log::error('fiscor.token_ilegible', ['empresa' => $this->empresa->id]);

                return null;
            }

            return is_string($t) && preg_match(self::TOKEN_RE, $t, $m) === 1 && $m[1] === $ambiente ? $t : null;
        }

        $cifrado = SuperAdminConfig::get(sprintf(self::CONFIG_TOKEN, $ambiente));
        if (! is_string($cifrado) || $cifrado === '') {
            return null;
        }

        try {
            return Crypt::decryptString($cifrado);
        } catch (DecryptException) {
            // APP_KEY cambió: la key guardada ya no sirve, hay que volver a pegarla.
            Log::error('fiscor.token_ilegible', ['ambiente' => $ambiente]);

            return null;
        }
    }

    private function tokenEnv(string $ambiente): ?string
    {
        $t = config("services.fiscor.{$ambiente}_token");

        return is_string($t) && trim($t) !== '' ? trim($t) : null;
    }

    /** @return array{0: string, 1: string} */
    private function partes(string $pacId): array
    {
        if (! preg_match('/^(test|live):([0-9a-z]{26})$/', $pacId, $m)) {
            throw new RuntimeException('Identificador de Fiscor inválido.');
        }

        return [$m[1], $m[2]];
    }
}
