<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use App\Services\Pac\FiscorPac;
use App\Services\Pac\PacManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Un negocio con pac_provider=fiscor conecta SU cuenta de Fiscor pegando su API key. */
class FiscorTenantTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://fiscor.test/api/v1';
    private const KEY_NEGOCIO = 'fo_live_c0ffee123456_NEGOCIONEGOCIONEGOCIO1234567890';
    private const KEY_EVENTPOS = 'fo_live_a1b2c3d4e5f6_EVENTPOSEVENTPOSEVENTPOS12345678';

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.fiscor.url' => 'https://fiscor.test', 'services.fiscor.live_token' => self::KEY_EVENTPOS]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda', 'slug' => 'tienda-fiscor', 'email' => 't@example.test',
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10),
        ]);
        $this->empresa->forceFill(['pac_provider' => 'fiscor'])->save();
        app()->instance('tenant_id', $this->empresa->id);

        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        Permission::findOrCreate('gestionar facturacion', 'web');
        $this->user->givePermissionTo('gestionar facturacion');
    }

    private function me(): array
    {
        return [
            'api_version' => 'v1',
            'integration' => ['system' => 'eventpos', 'prefix' => 'c0ffee123456', 'environment' => 'live', 'scopes' => [], 'limits' => []],
            'issuer' => ['rfc' => 'TIE•••••••AB1'], 'account' => ['type' => 'principal', 'name' => 'Principal'], 'credits' => ['available' => 40],
        ];
    }

    public function test_fiscor_ya_es_un_pac_que_puede_usar_un_negocio(): void
    {
        $this->assertContains('fiscor', PacManager::PROVIDERS);
    }

    public function test_el_negocio_conecta_su_cuenta_y_la_key_queda_cifrada(): void
    {
        Http::fake([self::BASE.'/me' => Http::response($this->me())]);

        $this->actingAs($this->user)
            ->postJson('/api/facturacion/fiscor', ['api_key' => self::KEY_NEGOCIO])
            ->assertOk()
            ->assertJsonPath('data.conectado', true)
            ->assertJsonPath('data.ambiente', 'live')
            ->assertJsonPath('data.conexion.creditos', 40)
            ->assertJsonMissingPath('data.api_key');

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.self::KEY_NEGOCIO));
        $crudo = DB::table('empresas')->where('id', $this->empresa->id)->value('fiscor_token');
        $this->assertNotSame(self::KEY_NEGOCIO, $crudo, 'En BD va cifrada');
        $this->assertSame(self::KEY_NEGOCIO, $this->empresa->fresh()->fiscor_token);
        $this->assertArrayNotHasKey('fiscor_token', $this->empresa->fresh()->toArray());
    }

    public function test_key_rechazada_no_se_guarda(): void
    {
        Http::fake([self::BASE.'/me' => Http::response(['error' => ['code' => 'TOKEN_REVOKED', 'message' => 'x']], 401)]);

        $this->actingAs($this->user)
            ->postJson('/api/facturacion/fiscor', ['api_key' => self::KEY_NEGOCIO])
            ->assertStatus(422);

        $this->assertNull($this->empresa->fresh()->fiscor_token);
    }

    public function test_solo_si_el_superadmin_le_asigno_fiscor(): void
    {
        $this->empresa->forceFill(['pac_provider' => 'cfdi_express'])->save();

        $this->actingAs($this->user)
            ->postJson('/api/facturacion/fiscor', ['api_key' => self::KEY_NEGOCIO])
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_sin_permiso_no_puede_conectar(): void
    {
        $otro = User::query()->create(['name' => 'Cajero', 'email' => 'c@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);

        $this->actingAs($otro)->postJson('/api/facturacion/fiscor', ['api_key' => self::KEY_NEGOCIO])->assertForbidden();
    }

    public function test_el_negocio_nunca_usa_la_key_de_eventpos(): void
    {
        // Sin key propia: aunque EventPOS tenga la suya en el .env, el negocio no está conectado.
        $pac = PacManager::for($this->empresa->fresh());
        $this->assertInstanceOf(FiscorPac::class, $pac);
        $this->assertNull($pac->ambienteEmpresa());
        $this->assertFalse($pac->configurado('live'));
    }

    public function test_desconectar_borra_la_key(): void
    {
        $this->empresa->forceFill(['fiscor_token' => self::KEY_NEGOCIO])->save();

        $this->actingAs($this->user)->deleteJson('/api/facturacion/fiscor')
            ->assertOk()->assertJsonPath('data.conectado', false);

        $this->assertNull($this->empresa->fresh()->fiscor_token);
    }

    // ── Ventas con la API 1.2 ───────────────────────────────────────────────

    private const ID = '01jbq7z3k9m2x8v4c6t5r1n0pa';
    private const UUID = 'ED37DFB8-497E-42EE-87F4-9545AB86C412';

    private function me12(array $cap = []): array
    {
        return $this->me() + [
            'config' => ['series' => 'A', 'payment_forms' => ['01', '04', '28'], 'pricing_mode' => 'total_with_tax', 'send_email_default' => false],
            'contract' => '1.2',
            'capabilities' => array_replace_recursive([
                'item_fiscal_fields' => true, 'vat_rates' => ['0.16', '0.08', '0', 'exempt'],
                'public_receiver' => ['enabled' => true, 'mode' => 'per_sale', 'default_periodicity' => '01', 'border_vat' => false],
                'moral_receivers' => true, 'foreign_receivers' => false,
                'retentions' => ['profile' => 'auto', 'to_moral' => null],
                'cancel' => true, 'cancel_reasons' => ['01', '02', '03', '04'], 'payment_forms' => ['01', '04', '28'],
                'webhooks' => ['enabled' => false, 'events' => []],
            ], $cap),
        ];
    }

    private function emision(string $status, ?string $uuid = null, array $extra = []): array
    {
        return array_replace([
            'id' => self::ID, 'status' => $status, 'external_reference' => 'venta-7', 'environment' => 'live',
            'attempts' => 0, 'error' => null, 'expected_totals' => null, 'rejected_attempts' => 0, 'email' => null,
            'invoice' => $uuid ? ['uuid' => $uuid, 'series' => 'A', 'folio' => '1', 'subtotal' => '327.59', 'tax' => '52.41', 'total' => '380.00', 'stamped_at' => now()->toIso8601String(), 'status' => 'active', 'public' => false] : null,
            'links' => ['self' => '/invoices/'.self::ID], 'cancellation' => null,
        ], $extra);
    }

    /** Invoice normalizado como lo arma FacturacionController::buildNormalizedInvoice() + datos de Fiscor. */
    private function invoice(array $receptor = [], array $extra = []): array
    {
        return array_replace([
            'referencia' => 'V-000007', 'referencia_externa' => 'venta-7', 'forma_pago' => '04', 'metodo_pago' => 'PUE',
            'tasa_iva' => 0.16, 'fecha_pago' => '2026-12-16T18:03:00-06:00', 'email' => 'cliente@example.test',
            'receptor' => array_replace(['rfc' => 'LIPC980601PC6', 'nombre' => 'Cristian Lira', 'regimen_fiscal' => '612', 'codigo_postal' => '01160', 'uso_cfdi' => 'G03', 'es_publico' => false], $receptor),
            'items' => [
                ['descripcion' => 'HAMBURGUESA DOBLE', 'clave_sat' => '90101501', 'clave_unidad' => 'H87', 'unidad' => 'Pieza', 'cantidad' => 2, 'precio_con_iva' => 119, 'importe' => 238.0, 'codigo' => 'HB-002'],
                ['descripcion' => 'QUESO OAXACA', 'clave_sat' => '01010101', 'clave_unidad' => 'KGM', 'unidad' => 'Pieza', 'cantidad' => 0.75, 'precio_con_iva' => 190, 'importe' => 142.5, 'codigo' => ''],
            ],
        ], $extra);
    }

    private function pac(): FiscorPac
    {
        $this->empresa->forceFill(['fiscor_token' => self::KEY_NEGOCIO])->save();

        return (new FiscorPac($this->empresa->fresh()))->sinEspera();
    }

    private function enviado(string $sufijo): array
    {
        $req = collect(Http::recorded())->first(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), $sufijo));
        $this->assertNotNull($req, "No se envió POST {$sufijo}");

        return $req[0]->data();
    }

    /** Valida el cuerpo contra el OpenAPI de Fiscor (copia en tests/Fixtures/fiscor). */
    private function cumpleContrato(array $schema, array $data, string $path = 'body'): void
    {
        static $spec;
        $spec ??= json_decode(file_get_contents(base_path('tests/Fixtures/fiscor/fiscalone-internal-v1.json')), true);
        while (isset($schema['$ref'])) {
            $schema = $spec['components']['schemas'][basename($schema['$ref'])];
        }
        foreach ($schema['required'] ?? [] as $req) {
            $this->assertArrayHasKey($req, $data, "falta {$path}.{$req}");
        }
        foreach ($data as $k => $v) {
            $this->assertArrayHasKey($k, $schema['properties'] ?? [], "{$path}.{$k} no existe en el contrato");
            $prop = $schema['properties'][$k];
            while (isset($prop['$ref'])) {
                $prop = $spec['components']['schemas'][basename($prop['$ref'])];
            }
            if (isset($prop['enum'])) {
                $this->assertContains($v, $prop['enum'], "{$path}.{$k}");
            }
            if (isset($prop['pattern']) && is_string($v)) {
                $this->assertMatchesRegularExpression('/'.$prop['pattern'].'/', $v, "{$path}.{$k}");
            }
            if (($prop['type'] ?? null) === 'string') {
                $this->assertIsString($v, "{$path}.{$k} debe ser texto");
            }
            if (is_array($v) && ($prop['type'] ?? null) === 'object') {
                $this->cumpleContrato($prop, $v, "{$path}.{$k}");
            }
            if (is_array($v) && ($prop['type'] ?? null) === 'array') {
                foreach ($v as $i => $item) {
                    $this->cumpleContrato($prop['items'], $item, "{$path}.{$k}[{$i}]");
                }
            }
        }
    }

    public function test_venta_con_rfc_manda_partidas_con_claves_y_cumple_el_contrato(): void
    {
        Http::fake([
            self::BASE.'/me' => Http::response($this->me12()),
            self::BASE.'/invoices' => Http::response($this->emision('queued'), 202),
        ]);

        $r = $this->pac()->crearFactura([], $this->invoice());
        $this->assertSame(FiscorPac::EN_PROCESO, $r['status']);
        $this->assertSame('live:'.self::ID, $r['pac_id']);

        $body = $this->enviado('/invoices');
        $spec = json_decode(file_get_contents(base_path('tests/Fixtures/fiscor/fiscalone-internal-v1.json')), true);
        $this->cumpleContrato($spec['paths']['/invoices']['post']['requestBody']['content']['application/json']['schema'], $body);
        $this->cumpleContrato(['$ref' => '#/components/schemas/Receiver'], $body['receiver'], 'body.receiver');

        $this->assertSame('venta-7', $body['external_reference']);
        $this->assertSame('live', $body['environment']);
        $this->assertSame('04', $body['payment']['form']);
        $this->assertSame(['2', '0.75'], array_column($body['items'], 'quantity'));
        $this->assertSame(['238.00', '142.50'], array_column($body['items'], 'total'));
        $this->assertSame('90101501', $body['items'][0]['product_code']);
        $this->assertSame('HB-002', $body['items'][0]['sku']);
        $this->assertArrayNotHasKey('unit_code', $body['items'][0], 'H87 por default: usa la de la key');
        $this->assertArrayNotHasKey('product_code', $body['items'][1], '01010101: usa la de la key');
        $this->assertSame('KGM', $body['items'][1]['unit_code']);
        $this->assertSame('0.16', $body['items'][1]['vat_rate']);
        $this->assertSame('cliente@example.test', $body['email']);
        $this->assertTrue($body['send_email']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/invoices') && $r->hasHeader('Authorization', 'Bearer '.self::KEY_NEGOCIO) && $r->hasHeader('Idempotency-Key'));
    }

    public function test_publico_en_general_manda_receiver_public(): void
    {
        Http::fake([
            self::BASE.'/me' => Http::response($this->me12()),
            self::BASE.'/invoices' => Http::response($this->emision('queued'), 202),
        ]);

        $this->pac()->crearFactura([], $this->invoice(['rfc' => 'XAXX010101000', 'es_publico' => true], ['email' => null]));

        $body = $this->enviado('/invoices');
        $this->assertSame(['public' => true], $body['receiver']);
        $this->assertArrayNotHasKey('global', $body, 'Fiscor elige el periodo (RESICO: mensual)');
        $this->assertArrayNotHasKey('product_code', $body['items'][0]);
        $this->assertFalse($body['send_email']);
    }

    public function test_sin_capacidad_de_publico_o_morales_no_llega_a_fiscor(): void
    {
        Http::fake([self::BASE.'/me' => Http::response($this->me12(['public_receiver' => ['enabled' => false], 'moral_receivers' => false]))]);
        $pac = $this->pac();

        foreach ([[['rfc' => 'XAXX010101000', 'es_publico' => true], 'público en general'], [['rfc' => 'XIA190128J61'], 'personas morales']] as [$receptor, $texto]) {
            try {
                $pac->crearFactura([], $this->invoice($receptor));
                $this->fail('Debió fallar');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($texto, $e->getMessage());
            }
        }
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/invoices'));
    }

    public function test_venta_a_credito_no_se_factura(): void
    {
        Http::fake([self::BASE.'/me' => Http::response($this->me12())]);

        $this->expectExceptionMessage('ventas a crédito');
        $this->pac()->crearFactura([], $this->invoice([], ['forma_pago' => '99']));
    }

    public function test_fiscor_sin_contrato_12_no_factura_ventas(): void
    {
        Http::fake([self::BASE.'/me' => Http::response($this->me())]);

        $this->expectExceptionMessage('requiere la versión 1.2');
        $this->pac()->crearFactura([], $this->invoice());
    }

    public function test_emision_rechazada_se_corrige_con_retry_nunca_con_otro_post(): void
    {
        $fallida = $this->emision('failed', null, ['error' => ['code' => 'RECEIVER_INVALID', 'message' => 'RFC no registrado', 'retryable' => false, 'correctable' => true]]);
        Http::fake([
            self::BASE.'/me' => Http::response($this->me12()),
            // El usuario corrigió el RFC: el cuerpo cambió y la referencia ya existe.
            self::BASE.'/invoices' => Http::response(['error' => ['code' => 'DUPLICATE_REFERENCE', 'message' => 'x', 'request_id' => 'req_x', 'emission_id' => self::ID, 'correctable' => true]], 409),
            self::BASE.'/invoices/'.self::ID => Http::response($fallida),
            self::BASE.'/invoices/'.self::ID.'/retry' => Http::response($this->emision('stamped', self::UUID, ['attempts' => 1]), 202),
            self::BASE.'/invoices/'.self::ID.'/xml' => Http::response('<cfdi/>'),
        ]);

        $r = $this->pac()->crearFactura([], $this->invoice(['rfc' => 'LIPC980601PC6']));

        $this->assertSame('timbrado', $r['status']);
        $this->assertSame(self::UUID, $r['uuid']);
        $this->assertSame('LIPC980601PC6', $this->enviado('/retry')['receiver']['rfc']);
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/invoices'))->count());
    }

    public function test_mismo_cuerpo_tras_rechazo_tambien_usa_retry(): void
    {
        $fallida = $this->emision('failed', null, ['error' => ['code' => 'INSUFFICIENT_CREDITS', 'message' => 'x', 'retryable' => true, 'correctable' => true]]);
        Http::fake([
            self::BASE.'/me' => Http::response($this->me12()),
            self::BASE.'/invoices' => Http::response($fallida, 202, ['Idempotent-Replayed' => 'true']),
            self::BASE.'/invoices/'.self::ID.'/retry' => Http::response($this->emision('queued', null, ['attempts' => 1]), 202),
        ]);

        $this->assertSame(FiscorPac::EN_PROCESO, $this->pac()->crearFactura([], $this->invoice())['status']);
        $this->enviado('/retry');
    }

    public function test_sync_termina_la_venta_en_proceso_y_concilia_la_cancelacion(): void
    {
        $this->empresa->forceFill(['fiscor_token' => self::KEY_NEGOCIO])->save();
        $base = ['empresa_id' => $this->empresa->id, 'user_id' => $this->user->id, 'subtotal' => 100, 'impuesto' => 0, 'total' => 100,
            'tipo_pago' => 'efectivo', 'estado' => 'completada', 'cfdi_pac' => 'fiscor', 'cfdi_pac_id' => 'live:'.self::ID,
            'created_at' => now(), 'updated_at' => now()->subHour()];
        $enProceso = DB::table('ventas')->insertGetId($base + ['folio' => 'V-1', 'cfdi_status' => 'en_proceso']);
        $cancelando = DB::table('ventas')->insertGetId(['folio' => 'V-2', 'cfdi_status' => 'cancellation_requested', 'cfdi_uuid' => self::UUID, 'cfdi_pac_id' => 'live:01jbq7z3k9m2x8v4c6t5r1n0pb'] + $base);

        $cancelada = $this->emision('stamped', self::UUID);
        $cancelada['id'] = '01jbq7z3k9m2x8v4c6t5r1n0pb';
        $cancelada['invoice']['status'] = 'cancelled';
        Http::fake([
            self::BASE.'/invoices/'.self::ID => Http::response($this->emision('stamped', self::UUID)),
            self::BASE.'/invoices/'.self::ID.'/xml' => Http::response('<cfdi/>'),
            self::BASE.'/invoices/01jbq7z3k9m2x8v4c6t5r1n0pb' => Http::response($cancelada),
        ]);
        app()->forgetInstance('tenant_id');

        $this->artisan('fiscor:sync')->assertSuccessful();

        $v = DB::table('ventas')->find($enProceso);
        $this->assertSame('timbrado', $v->cfdi_status);
        $this->assertSame(self::UUID, $v->cfdi_uuid);
        $this->assertSame('<cfdi/>', $v->cfdi_xml);
        $this->assertSame('cancelado', DB::table('ventas')->find($cancelando)->cfdi_status);
    }

    private function ventaFacturada(): int
    {
        $this->empresa->forceFill(['fiscor_token' => self::KEY_NEGOCIO])->save();
        Permission::findOrCreate('cancelar ventas', 'web');
        $this->user->givePermissionTo('cancelar ventas');

        return DB::table('ventas')->insertGetId(['empresa_id' => $this->empresa->id, 'user_id' => $this->user->id, 'folio' => 'V-9',
            'subtotal' => 100, 'impuesto' => 0, 'total' => 100, 'tipo_pago' => 'efectivo', 'estado' => 'completada',
            'cfdi_pac' => 'fiscor', 'cfdi_pac_id' => 'live:'.self::ID, 'cfdi_uuid' => self::UUID, 'cfdi_status' => 'timbrado',
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_cancelar_la_venta_cancela_su_cfdi_con_motivo_03(): void
    {
        $id = $this->ventaFacturada();
        Http::fake([self::BASE.'/invoices/'.self::ID.'/cancel' => Http::response(['result' => 'cancelled'] + $this->emision('stamped', self::UUID), 200)]);

        $this->actingAs($this->user)->postJson("/api/ventas/{$id}/cancelar")->assertOk();

        $v = DB::table('ventas')->find($id);
        $this->assertSame('cancelada', $v->estado);
        $this->assertSame('cancelado', $v->cfdi_status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cancel') && $r['reason'] === '03');
    }

    public function test_si_el_sat_rechaza_la_cancelacion_la_venta_no_se_cancela(): void
    {
        $id = $this->ventaFacturada();
        Http::fake([self::BASE.'/invoices/'.self::ID.'/cancel' => Http::response(['error' => ['code' => 'CANCEL_REJECTED', 'message' => 'Rechazada', 'request_id' => 'req_x']], 409)]);

        $this->actingAs($this->user)->postJson("/api/ventas/{$id}/cancelar")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'la venta no se canceló'));

        $v = DB::table('ventas')->find($id);
        $this->assertSame('completada', $v->estado);
        $this->assertSame('timbrado', $v->cfdi_status);
    }
}
