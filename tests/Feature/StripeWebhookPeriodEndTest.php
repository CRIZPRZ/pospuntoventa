<?php

namespace Tests\Feature;

use App\Models\Empresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regresión: desde la API basil (2025-03-31) Stripe mueve `current_period_end` de la raíz
 * de la suscripción a `items.data[]`. El webhook solo leía la raíz y plan_vigente_hasta
 * nunca se actualizaba al pagar.
 */
class StripeWebhookPeriodEndTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_period_end';

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.webhook_secret' => self::SECRET]);

        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda', 'slug' => 'tienda-stripe', 'email' => 'stripe@example.test',
            'stripe_customer_id' => 'cus_test', 'plan_estado' => 'trial',
            'plan_vigente_hasta' => '2026-09-03 01:12:22',
        ]);
    }

    private function postEvent(string $eventId, array $subscription): void
    {
        $payload = json_encode([
            'id' => $eventId, 'object' => 'event', 'type' => 'customer.subscription.updated',
            'data' => ['object' => array_merge([
                'id' => 'sub_test', 'object' => 'subscription', 'customer' => 'cus_test',
                'status' => 'active', 'metadata' => [],
            ], $subscription)],
        ]);
        $t = time();
        $signature = hash_hmac('sha256', "{$t}.{$payload}", self::SECRET);

        $this->call('POST', '/api/webhook/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$t},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();
    }

    public function test_api_nueva_lee_fin_de_periodo_desde_items(): void
    {
        $fin = 1799873201; // 2027-01-13
        $this->postEvent('evt_items', ['items' => ['object' => 'list', 'data' => [
            ['id' => 'si_1', 'object' => 'subscription_item', 'current_period_end' => $fin],
        ]]]);

        $this->assertSame($fin, $this->empresa->fresh()->plan_vigente_hasta->timestamp);
        $this->assertSame('activo', $this->empresa->fresh()->plan_estado);
    }

    public function test_api_vieja_sigue_leyendo_la_raiz(): void
    {
        $fin = 1799873201;
        $this->postEvent('evt_root', ['current_period_end' => $fin]);

        $this->assertSame($fin, $this->empresa->fresh()->plan_vigente_hasta->timestamp);
    }
}
