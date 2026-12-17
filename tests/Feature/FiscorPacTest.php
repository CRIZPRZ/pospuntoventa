<?php

namespace Tests\Feature;

use App\Jobs\EnviarFacturaFiscor;
use App\Mail\FacturaSuscripcionMail;
use App\Models\Empresa;
use App\Models\SuscripcionFactura;
use App\Services\Pac\FiscorPac;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class FiscorPacTest extends TestCase
{
    use RefreshDatabase;

    private const ID = '01jbq7z3k9m2x8v4c6t5r1n0pa';
    private const BASE = 'https://fiscor.test/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        config([
            'services.fiscor.url' => 'https://fiscor.test',
            'services.fiscor.test_token' => 'fo_test_a1b2c3d4e5f6_'.str_repeat('X', 48),
            'services.fiscor.live_token' => null,
        ]);
    }

    private function invoice(array $receptor = []): array
    {
        return [
            'referencia'  => 'in_1Q2w3E4r5T6y',
            'metodo_pago' => 'PUE',
            'forma_pago'  => '28',
            'receptor'    => array_merge([
                'es_publico' => false, 'rfc' => 'xiq190128j6a', 'nombre' => 'Juan Pérez López',
                'codigo_postal' => '01160', 'regimen_fiscal' => '612', 'uso_cfdi' => 'G03',
            ], $receptor),
            'items' => [['descripcion' => 'Suscripción EventPOS — Pro', 'cantidad' => 1, 'precio_con_iva' => 999]],
        ];
    }

    private function emision(string $status, ?string $uuid = null): array
    {
        return [
            'id' => self::ID, 'status' => $status, 'external_reference' => 'in_1Q2w3E4r5T6y', 'environment' => 'test',
            'attempts' => 0, 'error' => null, 'expected_totals' => null, 'rejected_attempts' => 0, 'email' => null,
            'invoice' => $uuid ? ['uuid' => $uuid, 'series' => 'F', 'folio' => '10', 'subtotal' => '861.21', 'tax' => '137.79', 'total' => '999.00', 'stamped_at' => now()->toIso8601String()] : null,
            'links' => ['self' => '/invoices/'.self::ID],
        ];
    }

    public function test_emite_y_devuelve_el_cfdi_timbrado(): void
    {
        $uuid = '6f1e1c9a-1111-4222-8333-944455556666';
        Http::fake([
            self::BASE.'/invoices' => Http::response($this->emision('queued'), 202),
            self::BASE.'/invoices/'.self::ID => Http::response($this->emision('stamped', $uuid)),
            self::BASE.'/invoices/'.self::ID.'/xml' => Http::response('<cfdi:Comprobante/>', 200, ['Content-Type' => 'application/xml']),
        ]);

        $r = (new FiscorPac())->crearFactura(['ambiente' => 'test'], $this->invoice());

        $this->assertSame(['uuid' => $uuid, 'pac_id' => 'test:'.self::ID, 'xml' => '<cfdi:Comprobante/>', 'status' => 'timbrado', 'total' => '999.00', 'retenido' => null], $r);

        Http::assertSent(function (Request $req) {
            if ($req->method() !== 'POST') {
                return false;
            }
            $b = $req->data();

            return $req->url() === self::BASE.'/invoices'
                && $req->hasHeader('Authorization', 'Bearer '.config('services.fiscor.test_token'))
                && preg_match('/^[0-9a-f-]{36}$/', $req->header('Idempotency-Key')[0]) === 1
                && $b['environment'] === 'test'
                && $b['external_reference'] === 'in_1Q2w3E4r5T6y'
                && $b['receiver'] === ['rfc' => 'XIQ190128J6A', 'legal_name' => 'JUAN PÉREZ LÓPEZ', 'tax_regime' => '612', 'postal_code' => '01160', 'cfdi_use' => 'G03']
                && $b['payment']['method'] === 'PUE' && $b['payment']['form'] === '28' && $b['payment']['currency'] === 'MXN'
                && $b['pricing_mode'] === 'total_with_tax'
                && $b['items'] === [['description' => 'Suscripción EventPOS — Pro', 'quantity' => '1', 'total' => '999.00']]
                && $b['send_email'] === false;
        });
    }

    /**
     * El cuerpo que mandamos cumple el contrato OpenAPI de Fiscor (copia de
     * fiscalone/docs/api/fiscalone-internal-v1.json). Cuando Fiscor publique otra
     * versión, copiar el archivo de nuevo y correr los tests.
     */
    public function test_el_cuerpo_cumple_el_contrato_de_fiscor(): void
    {
        Http::fake([self::BASE.'/invoices' => Http::response($this->emision('queued'), 202)]);
        (new FiscorPac())->sinEspera()->crearFactura(['ambiente' => 'test'], $this->invoice());

        $spec = json_decode(file_get_contents(base_path('tests/Fixtures/fiscor/fiscalone-internal-v1.json')), true);
        $res = function (array $s) use ($spec) {
            while (isset($s['$ref'])) {
                $s = $spec['components']['schemas'][basename($s['$ref'])];
            }

            return $s;
        };
        $check = function (array $schema, array $data, string $path) use (&$check, $res) {
            $schema = $res($schema);
            foreach ($schema['required'] ?? [] as $req) {
                $this->assertArrayHasKey($req, $data, "falta {$path}.{$req}");
            }
            foreach ($data as $k => $v) {
                $this->assertArrayHasKey($k, $schema['properties'] ?? [], "{$path}.{$k} no existe en el contrato");
                $prop = $res($schema['properties'][$k]);
                if (isset($prop['enum'])) {
                    $this->assertContains($v, $prop['enum'], "{$path}.{$k}");
                }
                if (is_array($v) && ($prop['type'] ?? null) === 'object') {
                    $check($prop, $v, "{$path}.{$k}");
                }
                if (is_array($v) && ($prop['type'] ?? null) === 'array') {
                    foreach ($v as $i => $item) {
                        $check($prop['items'], $item, "{$path}.{$k}[{$i}]");
                    }
                }
                if (($prop['type'] ?? null) === 'string') {
                    $this->assertIsString($v, "{$path}.{$k} debe ser texto");
                }
            }
        };

        $body = collect(Http::recorded())->first()[0]->data();
        $check($spec['paths']['/invoices']['post']['requestBody']['content']['application/json']['schema'], $body, 'body');
    }

    public function test_mismo_cuerpo_misma_llave_de_idempotencia(): void
    {
        Http::fake([self::BASE.'/invoices' => Http::response($this->emision('queued'), 202)]);
        $pac = (new FiscorPac())->sinEspera();
        $inv = $this->invoice();
        $inv['fecha_pago'] = '2026-12-15T10:00:00-06:00';

        $pac->crearFactura(['ambiente' => 'test'], $inv);
        $pac->crearFactura(['ambiente' => 'test'], $inv);

        $llaves = collect(Http::recorded())->map(fn ($p) => $p[0]->header('Idempotency-Key')[0])->unique();
        $this->assertCount(1, $llaves);
    }

    public function test_si_no_termina_de_timbrar_queda_en_proceso(): void
    {
        Http::fake([self::BASE.'/invoices' => Http::response($this->emision('queued'), 202)]);

        $r = (new FiscorPac())->sinEspera()->crearFactura(['ambiente' => 'test'], $this->invoice());

        $this->assertSame(FiscorPac::EN_PROCESO, $r['status']);
        $this->assertNull($r['uuid']);
        $this->assertSame('test:'.self::ID, $r['pac_id']);
    }

    public function test_persona_moral_se_explica_en_espanol(): void
    {
        Http::fake([self::BASE.'/invoices' => Http::response(['error' => [
            'code' => 'RECEIVER_INVALID', 'message' => 'x', 'request_id' => 'req_01jbq7z3k9m2x8v4c6t5r1n0pb',
            'errors' => [['field' => 'rfc', 'code' => 'RECEIVER_MORAL_NOT_SUPPORTED', 'message' => 'x']],
        ]], 422)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('personas morales');
        (new FiscorPac())->crearFactura(['ambiente' => 'test'], $this->invoice(['rfc' => 'XIA190128J61']));
    }

    public function test_404_sin_cuerpo_es_la_allowlist(): void
    {
        Http::fake([self::BASE.'/me' => Http::response(['message' => 'Not Found.'], 404)]);

        $this->expectExceptionMessage('allowlist');
        (new FiscorPac())->test(['ambiente' => 'test']);
    }

    public function test_publico_en_general_no_llega_a_fiscor(): void
    {
        $this->expectExceptionMessage('público en general');
        (new FiscorPac())->crearFactura(['ambiente' => 'test'], $this->invoice(['es_publico' => true, 'rfc' => 'XAXX010101000']));
    }

    public function test_sin_token_del_ambiente_no_esta_configurado(): void
    {
        $pac = new FiscorPac();
        $this->assertTrue($pac->configurado('test'));
        $this->assertFalse($pac->configurado('live'));

        // Un token de test puesto en la variable de live tampoco sirve.
        config(['services.fiscor.live_token' => config('services.fiscor.test_token')]);
        $this->assertFalse($pac->configurado('live'));

        $this->expectExceptionMessage('pega tu API key (fo_live_');
        $pac->test(['ambiente' => 'live']);
    }

    public function test_cancelar_responde_cancelada_o_pendiente(): void
    {
        $base = $this->emision('stamped', 'ED37DFB8-497E-42EE-87F4-9545AB86C412');
        Http::fake([self::BASE.'/invoices/'.self::ID.'/cancel' => Http::sequence()
            ->push(['result' => 'cancelled'] + $base, 200)
            ->push(['result' => 'cancel_pending'] + $base, 202)
            ->push(['error' => ['code' => 'ALREADY_CANCELLED', 'message' => 'x', 'request_id' => 'req_x']], 409)
            ->push(['error' => ['code' => 'CANCEL_REJECTED', 'message' => 'El receptor rechazó', 'request_id' => 'req_x']], 409)]);

        $pac = new FiscorPac();
        $this->assertSame('cancelled', $pac->cancelarFactura([], 'test:'.self::ID, '02', null)['status']);
        $this->assertSame('cancel_pending', $pac->cancelarFactura([], 'test:'.self::ID, '03', null)['status']);
        $this->assertSame('cancelled', $pac->cancelarFactura([], 'test:'.self::ID, '02', null)['status']);

        try {
            $pac->cancelarFactura([], 'test:'.self::ID, '02', null);
            $this->fail('Debió fallar');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sigue vigente', $e->getMessage());
        }

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cancel') && $r->hasHeader('Idempotency-Key') && $r['reason'] === '02');
    }

    public function test_cancelar_motivo_01_exige_uuid_que_sustituye(): void
    {
        $this->expectExceptionMessage('UUID de la factura que sustituye');
        (new FiscorPac())->cancelarFactura([], 'test:'.self::ID, '01', null);
    }

    public function test_sync_completa_la_factura_y_manda_el_correo(): void
    {
        Mail::fake();
        $uuid = '6f1e1c9a-1111-4222-8333-944455556666';
        Http::fake([
            self::BASE.'/invoices/'.self::ID => Http::response($this->emision('stamped', $uuid)),
            self::BASE.'/invoices/'.self::ID.'/xml' => Http::response('<cfdi:Comprobante/>', 200, ['Content-Type' => 'application/xml']),
            self::BASE.'/invoices/'.self::ID.'/pdf' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        ]);
        $empresa = Empresa::query()->create(['nombre' => 'Tienda', 'slug' => 'tienda-fiscor', 'email' => 'dueno@example.test']);
        $factura = SuscripcionFactura::create([
            'empresa_id' => $empresa->id, 'stripe_invoice_id' => 'in_1Q2w3E4r5T6y', 'cfdi_pac' => 'fiscor',
            'cfdi_pac_id' => 'test:'.self::ID, 'cfdi_status' => FiscorPac::EN_PROCESO, 'receptor' => ['rfc' => 'XIQ190128J6A'],
            'monto' => 999, 'moneda' => 'MXN', 'concepto' => 'Suscripción',
        ]);

        $this->artisan('fiscor:sync')->assertSuccessful();

        $factura->refresh();
        $this->assertSame('timbrado', $factura->cfdi_status);
        $this->assertSame($uuid, $factura->cfdi_uuid);
        $this->assertSame('<cfdi:Comprobante/>', $factura->cfdi_xml);
        Mail::assertSent(FacturaSuscripcionMail::class, fn ($m) => $m->hasTo('dueno@example.test'));
    }

    public function test_correo_reintenta_si_el_pdf_no_esta_listo_y_guarda_el_xml(): void
    {
        Mail::fake();
        Http::fake([
            self::BASE.'/invoices/'.self::ID.'/xml' => Http::response('<cfdi:Comprobante/>', 200, ['Content-Type' => 'application/xml']),
            self::BASE.'/invoices/'.self::ID.'/pdf' => Http::sequence()
                ->push(['error' => ['code' => 'DOCUMENT_NOT_READY', 'message' => 'Generando']], 409, ['Retry-After' => '5'])
                ->push(['error' => ['code' => 'DOCUMENT_NOT_READY', 'message' => 'Generando']], 409, ['Retry-After' => '5'])
                ->push(['error' => ['code' => 'DOCUMENT_NOT_READY', 'message' => 'Generando']], 409, ['Retry-After' => '5'])
                ->push(['error' => ['code' => 'DOCUMENT_NOT_READY', 'message' => 'Generando']], 409, ['Retry-After' => '5'])
                ->push(['error' => ['code' => 'DOCUMENT_NOT_READY', 'message' => 'Generando']], 409, ['Retry-After' => '5'])
                ->push('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        ]);
        $empresa = Empresa::query()->create(['nombre' => 'Tienda', 'slug' => 'tienda-fiscor-2', 'email' => 'dueno@example.test']);
        $factura = SuscripcionFactura::create([
            'empresa_id' => $empresa->id, 'cfdi_pac' => 'fiscor', 'cfdi_pac_id' => 'test:'.self::ID,
            'cfdi_uuid' => '6f1e1c9a-1111-4222-8333-944455556666', 'cfdi_status' => 'timbrado', 'cfdi_xml' => null,
            'receptor' => ['rfc' => 'LIPC980601PC6'], 'monto' => 116, 'moneda' => 'MXN', 'concepto' => 'Manual',
        ]);

        // Primer intento: el PDF sigue generándose → el job falla y la cola lo reintenta.
        try {
            (new EnviarFacturaFiscor($factura->id, 'cliente@example.test'))->handle();
            $this->fail('Debió lanzar mientras el PDF no está listo');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('generando el PDF', $e->getMessage());
        }
        $this->assertSame('<cfdi:Comprobante/>', $factura->fresh()->cfdi_xml);
        Mail::assertNothingSent();

        // Reintento: ya está listo.
        (new EnviarFacturaFiscor($factura->id, 'cliente@example.test'))->handle();
        Mail::assertSent(FacturaSuscripcionMail::class, fn ($m) => $m->hasTo('cliente@example.test'));
    }

    private function me(string $ambiente = 'live'): array
    {
        return [
            'api_version' => 'v1',
            'integration' => ['system' => 'eventpos', 'prefix' => 'b1c2d3e4f5a6', 'environment' => $ambiente, 'scopes' => [], 'limits' => ['max_total_per_invoice' => '50000.00', 'max_invoices_per_day' => 200]],
            'issuer' => ['rfc' => 'CAC•••••••1P8'], 'account' => ['type' => 'connected', 'name' => 'EventPos'], 'credits' => ['available' => 120],
        ];
    }

    private function superadmin(): \App\Models\User
    {
        $u = \App\Models\User::factory()->create();
        $u->forceFill(['is_superadmin' => true])->save();

        return $u;
    }

    public function test_conectar_pegando_la_api_key_la_guarda_cifrada_y_detecta_el_ambiente(): void
    {
        $key = 'fo_live_b1c2d3e4f5a6_'.str_repeat('Z', 48);
        Http::fake([self::BASE.'/me' => Http::response($this->me('live'))]);

        $this->actingAs($this->superadmin())
            ->postJson('/api/superadmin/config-fiscal/fiscor/conectar', ['api_key' => "  {$key}\n"])
            ->assertOk()
            ->assertJsonPath('data.ambiente', 'live')
            ->assertJsonPath('data.origen.live', 'panel')
            ->assertJsonPath('data.conexion.cuenta', 'EventPos');

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.$key));
        $guardado = \App\Models\SuperAdminConfig::get('fiscor_live_token');
        $this->assertNotSame($key, $guardado, 'La API key no se guarda en claro');
        $this->assertSame($key, \Illuminate\Support\Facades\Crypt::decryptString($guardado));
        $this->assertSame('fiscor', \App\Models\SuperAdminConfig::get('fiscal_pac_provider'));
        $this->assertSame('live', \App\Models\SuperAdminConfig::get('fiscal_ambiente'));
        // La guardada gana sobre el .env.
        $this->assertTrue((new FiscorPac())->configurado('live'));
    }

    public function test_api_key_rechazada_por_fiscor_no_se_guarda(): void
    {
        Http::fake([self::BASE.'/me' => Http::response(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'x']], 401)]);

        $this->actingAs($this->superadmin())
            ->postJson('/api/superadmin/config-fiscal/fiscor/conectar', ['api_key' => 'fo_live_b1c2d3e4f5a6_'.str_repeat('Z', 48)])
            ->assertStatus(422)
            ->assertJsonPath('message', 'El token de Fiscor no es válido o fue revocado.');

        $this->assertNull(\App\Models\SuperAdminConfig::get('fiscor_live_token'));
    }

    public function test_api_key_con_formato_invalido_no_llama_a_fiscor(): void
    {
        $this->actingAs($this->superadmin())
            ->postJson('/api/superadmin/config-fiscal/fiscor/conectar', ['api_key' => 'sk_test_123'])
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_desconectar_olvida_la_key_y_vuelve_al_env(): void
    {
        \App\Models\SuperAdminConfig::set('fiscor_test_token', \Illuminate\Support\Facades\Crypt::encryptString('fo_test_b1c2d3e4f5a6_'.str_repeat('Z', 48)));
        $pac = new FiscorPac();
        $this->assertSame('panel', $pac->origenToken('test'));

        $this->actingAs($this->superadmin())->deleteJson('/api/superadmin/config-fiscal/fiscor/test')->assertOk();

        $this->assertSame('env', $pac->origenToken('test'));
    }

    public function test_conectar_es_solo_de_superadmin(): void
    {
        $this->actingAs(\App\Models\User::factory()->create())
            ->postJson('/api/superadmin/config-fiscal/fiscor/conectar', ['api_key' => 'fo_live_b1c2d3e4f5a6_'.str_repeat('Z', 48)])
            ->assertForbidden();
    }

    private function facturaTimbrada(): SuscripcionFactura
    {
        $empresa = Empresa::query()->create(['nombre' => 'Tienda', 'slug' => 'tienda-cancel', 'email' => 'dueno@example.test']);

        return SuscripcionFactura::create([
            'empresa_id' => $empresa->id, 'stripe_invoice_id' => null, 'cfdi_pac' => 'fiscor', 'cfdi_uuid' => 'ED37DFB8-497E-42EE-87F4-9545AB86C412',
            'cfdi_pac_id' => 'test:'.self::ID, 'cfdi_status' => 'timbrado', 'receptor' => ['rfc' => 'LIPC980601PC6', 'email' => 'c@example.test'],
            'monto' => 10, 'moneda' => 'MXN', 'concepto' => 'Servicio',
        ]);
    }

    public function test_superadmin_cancela_una_factura_de_eventpos(): void
    {
        $factura = $this->facturaTimbrada();
        Http::fake([self::BASE.'/invoices/'.self::ID.'/cancel' => Http::response(['result' => 'cancelled'] + $this->emision('stamped', $factura->cfdi_uuid), 200)]);

        $this->actingAs($this->superadmin())
            ->postJson("/api/superadmin/facturas/{$factura->id}/cancelar", ['motivo' => '02'])
            ->assertOk();

        $this->assertSame('cancelado', $factura->fresh()->cfdi_status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cancel') && $r['reason'] === '02');
    }

    public function test_cancelacion_pendiente_la_concilia_el_sync(): void
    {
        $factura = $this->facturaTimbrada();
        $factura->forceFill(['cfdi_status' => 'cancellation_requested', 'updated_at' => now()->subHour()])->saveQuietly();
        $e = $this->emision('stamped', $factura->cfdi_uuid);
        $e['invoice']['status'] = 'cancelled';
        Http::fake([self::BASE.'/invoices/'.self::ID => Http::response($e)]);

        $this->artisan('fiscor:sync')->assertSuccessful();

        $this->assertSame('cancelado', $factura->fresh()->cfdi_status);
    }

    public function test_factura_manual_igual_en_24h_pide_confirmacion(): void
    {
        $factura = $this->facturaTimbrada();

        $this->actingAs($this->superadmin())
            ->postJson("/api/superadmin/empresas/{$factura->empresa_id}/facturar-manual", [
                'monto' => 10, 'concepto' => 'Servicio',
                'receptor' => ['rfc' => 'lipc980601pc6', 'nombre' => 'X', 'codigo_postal' => '01160', 'regimen_fiscal' => '612', 'uso_cfdi' => 'G03', 'email' => 'c@example.test'],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'posible_duplicado');

        Http::assertNothingSent();
    }
}
