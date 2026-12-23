<?php

namespace Tests\Feature;

use App\Events\VentaCompletada;
use App\Models\Caja;
use App\Models\CobroTerminal;
use App\Models\Empresa;
use App\Models\MercadoPagoConfig;
use App\Models\MercadoPagoTerminal;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contra el Mercado Pago real, con credenciales de PRUEBA y su terminal virtual. No corre con la suite:
 *   docker exec -e MP_SANDBOX=1 ventas-app php artisan test --filter=MercadoPagoSandbox
 * Tarda ~3 min. No correr en paralelo: la terminal virtual acepta un solo cobro a la vez.
 * Necesita MERCADOPAGO_TEST_TOKEN en .env (Access Token de "Credenciales de prueba").
 */
class MercadoPagoSandboxTest extends TestCase
{
    use RefreshDatabase;

    private const TERMINAL = 'NEWLAND_N950__SBX0000001';

    private string $token;
    private Caja $caja;
    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        if (! getenv('MP_SANDBOX')) {
            $this->markTestSkipped('Usa MP_SANDBOX=1 para probar contra Mercado Pago.');
        }
        $this->token = Dotenv::parse(file_get_contents(base_path('.env')))['MERCADOPAGO_TEST_TOKEN'] ?? '';
        // Con una cuenta real la terminal cobraría de verdad.
        $yo = Http::withToken($this->token)->get('https://api.mercadopago.com/users/me');
        $this->assertContains('test_user', $yo->json('tags') ?? [], 'El token no es de una cuenta de prueba.');

        Event::fake([VentaCompletada::class]);
        $empresa = Empresa::query()->create(['nombre' => 'MP', 'slug' => 'mp', 'email' => 'mp@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
        $empresa->modulos()->create(['modulo_key' => 'mercado_pago', 'activo' => true]);
        $ids = ['empresa_id' => $empresa->id, 'sucursal_id' => Sucursal::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Centro', 'activo' => true])->id];
        $user = User::query()->create($ids + ['name' => 'Prueba', 'email' => 'mp-sbx@example.test', 'password' => 'secret123']);
        $user->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']));
        $this->caja = Caja::query()->create($ids + ['user_id' => $user->id, 'fondo_inicial' => 0, 'estado' => 'abierta', 'abierta_at' => now()]);
        $this->producto = Producto::query()->create($ids + ['nombre' => 'Blusa', 'precio' => 100, 'precio_compra' => 40, 'stock' => 5, 'control_stock' => true]);
        MercadoPagoConfig::query()->create(['empresa_id' => $empresa->id, 'mp_user_id' => (string) $yo->json('id'), 'access_token' => $this->token, 'token_expires_at' => now()->addMonth()]);
        MercadoPagoTerminal::query()->create($ids + ['terminal_id' => self::TERMINAL, 'nombre' => 'Virtual']);
        Sanctum::actingAs($user);
    }

    private function cobrar(): CobroTerminal
    {
        $uuid = (string) Str::uuid();
        $res = $this->postJson('/api/mercado-pago/cobros', ['uuid' => $uuid, 'terminal_id' => self::TERMINAL, 'tipo_pago' => 'tarjeta', 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1, 'precio_unitario' => 100]]]);
        $cobro = CobroTerminal::where('uuid', $uuid)->first();
        $this->assertNotNull($cobro, $res->getContent());
        $this->assertSame('pendiente', $cobro->estado, (string) $cobro->error);
        $this->assertNotNull($cobro->order_id);

        return $cobro;
    }

    private function simular(CobroTerminal $cobro, array $datos): void
    {
        $res = Http::withToken($this->token)->acceptJson()->post("https://api.mercadopago.com/v1/orders/{$cobro->order_id}/events", $datos);
        $this->assertTrue($res->successful(), "simular {$res->status()}: {$res->body()}");
    }

    /** Lo mismo que hace el POS: preguntar hasta que cambie. El simulador tarda ~50 s en aprobar o rechazar. */
    private function esperar(CobroTerminal $cobro, string $estado): CobroTerminal
    {
        for ($i = 0; $i < 35; $i++) {
            $this->getJson("/api/mercado-pago/cobros/{$cobro->uuid}")->assertOk();
            if ($cobro->refresh()->estado === $estado) {
                return $cobro;
            }
            sleep(2);
        }
        $orden = Http::withToken($this->token)->get("https://api.mercadopago.com/v1/orders/{$cobro->order_id}");
        $this->fail("Se esperaba {$estado} y quedó {$cobro->estado}. Orden: {$orden->json('status')} / {$orden->json('status_detail')}");
    }

    private function estadoOrden(CobroTerminal $cobro): ?string
    {
        return Http::withToken($this->token)->get("https://api.mercadopago.com/v1/orders/{$cobro->order_id}")->json('status');
    }

    public function test_aprobado_registra_una_venta_y_solo_se_cancela_si_se_devolvio_el_dinero(): void
    {
        $cobro = $this->cobrar();
        $this->assertSame(0, Venta::count());
        $this->simular($cobro, ['status' => 'processed', 'payment_method_type' => 'debit_card', 'payment_method_id' => 'debvisa', 'status_detail' => 'accredited']);
        $this->esperar($cobro, 'aprobado');
        $this->getJson("/api/mercado-pago/cobros/{$cobro->uuid}")->assertOk();

        $this->assertNull($cobro->error);
        $this->assertSame(1, Venta::count());
        $this->assertSame(4, (int) $this->producto->refresh()->stock);
        $this->assertDatabaseHas('pagos', ['venta_id' => $cobro->venta_id, 'metodo' => 'tarjeta', 'monto' => 100, 'referencia' => $cobro->payment_id]);

        // Mercado Pago no deja devolver pagos simulados: sirve para ver que sin devolución no se cancela.
        $this->postJson("/api/ventas/{$cobro->venta_id}/cancelar", ['motivo' => 'Prueba'])
            ->assertStatus(422)->assertJsonPath('code', 'devolucion_fallida');
        $this->assertNotSame('cancelada', Venta::find($cobro->venta_id)->estado);

        // Devuelto desde Mercado Pago: ahora la venta sí se cancela. El POST /refund solo se prueba con un pago real.
        $this->simular($cobro, ['status' => 'refunded']);
        for ($i = 0; $i < 35 && $this->estadoOrden($cobro) !== 'refunded'; $i++) {
            sleep(2);
        }
        $res = $this->postJson("/api/ventas/{$cobro->venta_id}/cancelar", ['motivo' => 'Prueba']);
        $this->assertSame(200, $res->status(), $res->getContent());
        $this->assertSame('reembolsado', $cobro->refresh()->estado);
        $this->assertSame(5, (int) $this->producto->refresh()->stock);
    }

    public function test_rechazado_no_registra_venta(): void
    {
        $cobro = $this->cobrar();
        $this->simular($cobro, ['status' => 'failed', 'payment_method_type' => 'credit_card', 'installments' => 1, 'payment_method_id' => 'visa', 'status_detail' => 'insufficient_amount']);
        $this->esperar($cobro, 'rechazado');
        $this->assertSame(0, Venta::count());
        $this->assertSame(5, (int) $this->producto->refresh()->stock);
    }

    public function test_cancelar_desde_el_pos(): void
    {
        $cobro = $this->cobrar();
        $res = $this->postJson("/api/mercado-pago/cobros/{$cobro->uuid}/cancelar");
        $this->assertSame(200, $res->status(), $res->getContent());
        $this->esperar($cobro, 'cancelado');
        $this->assertSame(0, Venta::count());
    }

    public function test_expirado_no_registra_venta(): void
    {
        $cobro = $this->cobrar();
        $this->simular($cobro, ['status' => 'expired']);
        $this->esperar($cobro, 'expirado');
        $this->assertSame(0, Venta::count());
    }
}
