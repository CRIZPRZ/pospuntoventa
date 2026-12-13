<?php

namespace Tests\Feature;

use App\Models\Configuracion;
use App\Models\Empresa;
use App\Models\Plan;
use App\Services\LoyaltyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Puntos de lealtad es un módulo por empresa (Empresa::MODULOS_POR_EMPRESA): lo prende
 * o apaga el superadmin y las sincronizaciones con el plan no lo tocan.
 */
class ModuloPuntosLealtadTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_modulos';

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.webhook_secret' => self::SECRET]);

        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda', 'slug' => 'tienda-modulo', 'email' => 'modulo@example.test',
            'stripe_customer_id' => 'cus_mod', 'plan_estado' => 'activo',
        ]);
        Configuracion::query()->create([
            'empresa_id' => $this->empresa->id,
            'config' => ['loyalty' => ['activo' => true, 'modo' => 'total', 'monto_por_punto' => 10, 'puntos_otorgados' => 1, 'valor_punto' => 1]],
        ]);
    }

    private function moduloPuntos(bool $activo): void
    {
        $this->empresa->modulos()->updateOrCreate(['modulo_key' => 'puntos_lealtad'], ['activo' => $activo]);
    }

    public function test_modulo_apagado_desactiva_los_puntos_aunque_el_negocio_los_tenga_activos(): void
    {
        $this->moduloPuntos(true);
        $this->assertTrue(app(LoyaltyService::class)->config($this->empresa->id)['activo']);

        $this->moduloPuntos(false);
        $this->assertFalse(app(LoyaltyService::class)->config($this->empresa->id)['activo']);
    }

    public function test_sincronizar_con_el_plan_no_toca_el_modulo_de_puntos(): void
    {
        $plan = Plan::query()->create([
            'nombre' => 'Pro', 'precio_mensual' => 999, 'tipo' => 'stripe', 'activo' => true,
            'modulos' => ['pos', 'ventas'],
        ]);
        $this->empresa->update(['plan_id' => $plan->id]);
        $this->moduloPuntos(false);                    // superadmin lo apagó
        $this->empresa->modulos()->create(['modulo_key' => 'whatsapp', 'activo' => true]); // no está en el plan

        // Renovación de Stripe: re-sincroniza módulos con el plan.
        $payload = json_encode([
            'id' => 'evt_mod', 'object' => 'event', 'type' => 'customer.subscription.updated',
            'data' => ['object' => [
                'id' => 'sub_mod', 'object' => 'subscription', 'customer' => 'cus_mod', 'status' => 'active',
                'metadata' => ['plan_id' => (string) $plan->id],
            ]],
        ]);
        $t = time();
        $this->call('POST', '/api/webhook/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$t},v1=" . hash_hmac('sha256', "{$t}.{$payload}", self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();

        $activos = $this->empresa->fresh()->modulosActivos();
        $this->assertContains('pos', $activos);
        $this->assertNotContains('whatsapp', $activos);           // módulos de plan sí se sincronizan
        $this->assertFalse($this->empresa->tieneModulo('puntos_lealtad')); // el de empresa se respeta

        // Y si estaba prendido, tampoco lo apaga.
        $this->moduloPuntos(true);
        $this->call('POST', '/api/webhook/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$t},v1=" . hash_hmac('sha256', "{$t}." . str_replace('evt_mod', 'evt_mod2', $payload), self::SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], str_replace('evt_mod', 'evt_mod2', $payload))->assertOk();
        $this->assertTrue($this->empresa->fresh()->tieneModulo('puntos_lealtad'));
    }
}
