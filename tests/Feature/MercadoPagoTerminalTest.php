<?php

namespace Tests\Feature;

use App\Events\VentaCompletada;
use App\Models\Caja;
use App\Models\CobroTerminal;
use App\Models\Empresa;
use App\Models\InventarioMovimiento;
use App\Models\MercadoPagoConfig;
use App\Models\MercadoPagoTerminal;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Cobro con terminal Point: una orden pagada = una venta, y nunca dos. */
class MercadoPagoTerminalTest extends TestCase
{
    use RefreshDatabase;

    private const TERMINAL = 'NEWLAND_N950__N950NCB1';

    private Empresa $empresa;
    private Sucursal $sucursal;
    private User $user;
    private Caja $caja;
    private Producto $producto;
    /** Estado que contesta el Mercado Pago simulado. */
    private string $estado = 'created';
    private int $statusCrear = 201;
    private string $uuid;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([VentaCompletada::class]);
        Http::preventStrayRequests();
        config(['services.mercadopago' => ['client_id' => 'app', 'client_secret' => 'sec', 'webhook_secret' => 'firma', 'redirect_uri' => null], 'app.frontend_url' => 'https://pos.test']);

        $this->empresa = Empresa::query()->create(['nombre' => 'MP', 'slug' => 'mp', 'email' => 'mp@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
        $this->empresa->modulos()->create(['modulo_key' => 'mercado_pago', 'activo' => true]);
        $this->sucursal = Sucursal::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Centro', 'activo' => true]);
        $this->user = $this->usuario('admin-mp@example.test');
        $this->user->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']));
        $this->caja = Caja::query()->create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'user_id' => $this->user->id, 'fondo_inicial' => 0, 'estado' => 'abierta', 'abierta_at' => now()]);
        $this->producto = Producto::query()->create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'nombre' => 'Blusa', 'precio' => 100, 'precio_compra' => 40, 'stock' => 5, 'control_stock' => true]);
        MercadoPagoConfig::query()->create(['empresa_id' => $this->empresa->id, 'mp_user_id' => '99', 'access_token' => 'tok-secreto', 'refresh_token' => 'ref', 'token_expires_at' => now()->addMonths(5)]);
        MercadoPagoTerminal::query()->create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'terminal_id' => self::TERMINAL, 'nombre' => 'Mostrador']);
        $this->uuid = (string) Str::uuid();
        Sanctum::actingAs($this->user);

        Http::fake(function ($req) {
            $orden = ['id' => 'ORD01ABC', 'external_reference' => $this->uuid, 'status' => $this->estado, 'transactions' => ['payments' => [['id' => 'PAY1', 'status_detail' => 'x', 'payment_method' => ['id' => 'debvisa']]]]];

            return match (true) {
                str_ends_with($req->url(), '/v1/orders') => Http::response($this->statusCrear < 400 ? $orden : ['errors' => [['message' => 'invalid terminal']]], $this->statusCrear),
                str_ends_with($req->url(), '/cancel')    => tap(Http::response($orden, 200), fn () => $this->estado = 'canceled'),
                str_ends_with($req->url(), '/refund')    => tap(Http::response($orden, 201), fn () => $this->estado = 'refunded'),
                str_contains($req->url(), '/v1/orders/') => Http::response($orden),
                str_contains($req->url(), '/terminals/v1/list') => Http::response(['data' => ['terminals' => [['id' => self::TERMINAL, 'operating_mode' => 'STANDALONE']]]]),
                str_contains($req->url(), '/terminals/v1/setup') => Http::response(['terminals' => []]),
                str_contains($req->url(), '/oauth/token') => Http::response(['access_token' => 'nuevo', 'refresh_token' => 'ref2', 'expires_in' => 15552000, 'user_id' => 99]),
            };
        });
    }

    private function usuario(string $email): User
    {
        return User::query()->create(['name' => 'Caja', 'email' => $email, 'password' => 'secret123', 'empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id]);
    }

    private function cobrar(int $cantidad = 2, ?string $uuid = null)
    {
        return $this->postJson('/api/mercado-pago/cobros', [
            'uuid' => $uuid ?? $this->uuid, 'terminal_id' => self::TERMINAL, 'tipo_pago' => 'tarjeta',
            'items' => [['producto_id' => $this->producto->id, 'cantidad' => $cantidad, 'precio_unitario' => 100]],
        ]);
    }

    private function consultar()
    {
        $this->travel(5)->seconds();

        return $this->getJson("/api/mercado-pago/cobros/{$this->uuid}");
    }

    private function aviso(string $secreto = 'firma')
    {
        $v1 = hash_hmac('sha256', 'id:ord01abc;request-id:req-1;ts:1742505638683;', $secreto);

        return $this->postJson('/api/mercado-pago/webhook?data.id=ORD01ABC&type=order', [
            'type' => 'order', 'action' => 'order.processed', 'data' => ['id' => 'ORD01ABC', 'external_reference' => $this->uuid],
        ], ['x-signature' => "ts=1742505638683,v1={$v1}", 'x-request-id' => 'req-1']);
    }

    public function test_la_venta_se_registra_hasta_que_se_aprueba_y_solo_una_vez(): void
    {
        $this->cobrar()->assertCreated()->assertJsonPath('estado', 'pendiente')->assertJsonPath('monto', 200);
        $this->assertSame(0, Venta::count());
        $this->assertSame(5, $this->producto->fresh()->stock);
        $this->assertSame(0, InventarioMovimiento::where('tipo', 'venta')->count());
        Http::assertSent(fn ($r) => $r->url() === 'https://api.mercadopago.com/v1/orders' && $r->hasHeader('X-Idempotency-Key', $this->uuid)
            && $r['transactions']['payments'][0]['amount'] === '200.00' && $r['config']['point']['terminal_id'] === self::TERMINAL);

        $this->consultar()->assertJsonPath('estado', 'pendiente');
        $this->estado = 'processed';
        $this->aviso()->assertOk();
        $this->aviso()->assertOk();
        $this->consultar()->assertJsonPath('estado', 'aprobado')->assertJsonPath('venta.pagos.0.referencia', 'PAY1');

        $this->assertSame(1, Venta::count());
        $venta = Venta::with('pagos')->first();
        $this->assertSame([$this->empresa->id, $this->sucursal->id, $this->user->id, 'tarjeta'], [(int) $venta->empresa_id, (int) $venta->sucursal_id, (int) $venta->user_id, $venta->tipo_pago]);
        $this->assertSame(3, $this->producto->fresh()->stock);
        $this->assertEquals(200, $this->caja->fresh()->total_tarjeta);
        Event::assertDispatchedTimes(VentaCompletada::class, 1);
    }

    public function test_repetir_el_mismo_cobro_no_manda_otra_orden(): void
    {
        $this->cobrar()->assertCreated();
        $this->cobrar()->assertCreated();
        $this->assertSame(1, CobroTerminal::count());
        Http::assertSentCount(1);
        // Otro cobro mientras la terminal espera
        $this->cobrar(1, (string) Str::uuid())->assertStatus(422);
    }

    public function test_sin_existencias_no_llega_a_la_terminal(): void
    {
        $this->cobrar(9)->assertStatus(422);
        $this->assertSame(0, CobroTerminal::count());
        Http::assertNothingSent();
    }

    public function test_firma_invalida_se_rechaza(): void
    {
        $this->cobrar();
        $this->estado = 'processed';
        $this->aviso('otra')->assertStatus(401);
        config(['services.mercadopago.webhook_secret' => null]);
        $this->aviso('')->assertStatus(401);
        $this->assertSame(0, Venta::count());
    }

    public function test_sync_registra_la_venta_si_no_llego_el_aviso(): void
    {
        $this->cobrar();
        $this->estado = 'processed';
        $this->travel(1)->minutes();
        $this->artisan('mercadopago:sync')->assertSuccessful();
        $this->assertSame(1, Venta::withoutGlobalScopes()->count());
    }

    public function test_pagado_sin_poder_guardar_la_venta_se_reintenta_o_se_devuelve(): void
    {
        $this->cobrar(5);
        $this->producto->update(['stock' => 1]);
        $this->estado = 'processed';
        $this->consultar()->assertJsonPath('estado', 'aprobado')->assertJsonPath('venta', null)->assertJsonPath('error', 'Stock insuficiente para Blusa');
        $this->assertSame(0, Venta::count());
        $this->getJson('/api/mercado-pago')->assertOk()->assertJsonCount(1, 'por_resolver');
        $this->getJson('/api/mercado-pago/cobros/pendiente')->assertJsonPath('cobro.uuid', $this->uuid);

        $this->producto->update(['stock' => 5]);
        $this->postJson("/api/mercado-pago/cobros/{$this->uuid}/reintentar")->assertOk()->assertJsonPath('error', null);
        $this->assertSame(1, Venta::count());
        // Ya con venta, el dinero solo se devuelve cancelándola
        $this->postJson("/api/mercado-pago/cobros/{$this->uuid}/devolver")->assertStatus(422);
    }

    public function test_devolver_un_cobro_sin_venta(): void
    {
        $this->cobrar(5);
        $this->producto->update(['stock' => 1]);
        $this->estado = 'processed';
        $this->consultar();
        $this->postJson("/api/mercado-pago/cobros/{$this->uuid}/devolver")->assertOk()->assertJsonPath('estado', 'reembolsado');
        $this->assertSame(0, Venta::count());
    }

    public function test_cancelar_en_la_terminal_no_deja_venta(): void
    {
        $this->cobrar();
        $this->postJson("/api/mercado-pago/cobros/{$this->uuid}/cancelar")->assertOk()->assertJsonPath('estado', 'cancelado');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/cancel') && $r->hasHeader('x-allow-cancelable-status', 'at_terminal'));
        $this->assertSame(0, Venta::count());
    }

    public function test_mercado_pago_rechaza_la_orden(): void
    {
        $this->statusCrear = 400;
        $this->cobrar()->assertCreated()->assertJsonPath('estado', 'error');
        // Error definitivo: la terminal queda libre
        $this->statusCrear = 201;
        $this->uuid = (string) Str::uuid();
        $this->cobrar()->assertJsonPath('estado', 'pendiente');
    }

    public function test_sin_respuesta_al_crear_pero_se_pago_igual_queda_la_venta(): void
    {
        $this->statusCrear = 500;
        $this->cobrar()->assertJsonPath('estado', 'sin_respuesta');
        $this->estado = 'processed';
        $this->aviso()->assertOk();
        $this->assertSame(1, Venta::count());
    }

    public function test_cancelar_la_venta_devuelve_el_dinero(): void
    {
        $this->cobrar();
        $this->estado = 'processed';
        $this->consultar();
        $this->postJson('/api/ventas/' . Venta::first()->id . '/cancelar')->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/orders/ORD01ABC/refund'));
        $this->assertSame('reembolsado', CobroTerminal::first()->estado);
        $this->assertSame('cancelada', Venta::first()->estado);
        $this->assertSame(5, $this->producto->fresh()->stock);
    }

    public function test_conexion_solo_admin_y_state_de_un_solo_uso(): void
    {
        $url = $this->getJson('/api/mercado-pago/auth-url')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('https://pos.test/mercado-pago/callback', $q['redirect_uri']);
        $this->postJson('/api/mercado-pago/connect', ['code' => 'c', 'state' => $q['state']])->assertOk();
        $this->postJson('/api/mercado-pago/connect', ['code' => 'c', 'state' => $q['state']])->assertStatus(422);

        $crudo = \DB::table('mercado_pago_configs')->first();
        $this->assertStringNotContainsString('nuevo', $crudo->access_token);
        $this->assertStringNotContainsString('nuevo', $this->getJson('/api/mercado-pago')->getContent());

        Sanctum::actingAs($this->usuario('cajero-mp@example.test'));
        $this->getJson('/api/mercado-pago/auth-url')->assertStatus(403);
        $this->postJson('/api/mercado-pago/disconnect')->assertStatus(403);
    }

    public function test_activar_terminal_la_pone_en_modo_pdv(): void
    {
        $this->postJson('/api/mercado-pago/terminales', ['terminal_id' => self::TERMINAL, 'nombre' => 'Caja 1'])->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r['terminals'][0]['operating_mode'] === 'PDV');
        $this->getJson('/api/mercado-pago/terminales')->assertJsonPath('0.nombre', 'Caja 1');
    }

    public function test_renueva_el_acceso_antes_de_vencer(): void
    {
        MercadoPagoConfig::query()->update(['token_expires_at' => now()->addDays(10)]);
        $this->artisan('mercadopago:refresh-tokens')->assertSuccessful();
        $config = MercadoPagoConfig::withoutGlobalScopes()->first();
        $this->assertSame(['nuevo', 'ref2'], [$config->access_token, $config->refresh_token]);
        $this->assertTrue($config->token_expires_at->gt(now()->addMonths(5)));
    }

    public function test_modulo_apagado_bloquea_el_cobro(): void
    {
        $this->empresa->modulos()->update(['activo' => false]);
        $this->cobrar()->assertStatus(403);
    }
}
