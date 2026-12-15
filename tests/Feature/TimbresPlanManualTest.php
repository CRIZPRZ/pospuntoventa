<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Un negocio con plan personalizado (tipo manual) no compra timbres con tarjeta:
 * los pide a soporte y se recargan desde superadmin.
 */
class TimbresPlanManualTest extends TestCase
{
    use RefreshDatabase;

    public function test_plan_manual_no_puede_comprar_timbres_con_stripe(): void
    {
        config(['services.stripe.secret' => 'sk_test_dummy']);

        $plan = Plan::query()->create([
            'nombre' => 'Personalizado', 'precio_mensual' => 700, 'tipo' => 'manual', 'activo' => true,
            'modulos' => ['pos'],
        ]);
        $empresa = Empresa::query()->create([
            'nombre' => 'Tienda manual', 'slug' => 'tienda-manual', 'email' => 'manual@example.test',
            'plan_id' => $plan->id, 'plan_estado' => 'activo', 'plan_vigente_hasta' => now()->addMonth(),
        ]);
        app()->instance('tenant_id', $empresa->id);

        Sanctum::actingAs(User::query()->create([
            'name' => 'Dueño', 'email' => 'duenio@example.test',
            'password' => 'secret123', 'empresa_id' => $empresa->id,
        ]));

        $this->postJson('/api/billing/comprar-timbres', [
            'cantidad' => 50,
            'success_url' => 'https://example.test/ok',
            'cancel_url' => 'https://example.test/cancel',
        ])->assertStatus(422)->assertJsonPath('message', 'Tu plan es personalizado. Contacta a soporte para recargar timbres.');
    }
}
