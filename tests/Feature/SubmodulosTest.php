<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Promocion;
use App\Models\User;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Inventario, Marcas, Promociones y Reparto se prenden y apagan por negocio (Empresa::SUBMODULOS). */
class SubmodulosTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;
    private User $dueno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda', 'slug' => 'submodulos', 'email' => 'sub@example.test',
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth(),
        ]);
        foreach (['pos', 'productos', 'categorias', 'reportes'] as $key) {
            $this->empresa->modulos()->create(['modulo_key' => $key, 'activo' => true]);
        }
        app()->instance('tenant_id', $this->empresa->id);
        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana-sub@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        foreach (['ver inventario', 'gestionar productos', 'gestionar promociones', 'gestionar marcas', 'ver reparto'] as $p) {
            Permission::findOrCreate($p, 'web');
            $this->user->givePermissionTo($p);
        }
        $this->dueno = User::query()->create(['name' => 'Dueño', 'email' => 'dueno-sub@example.test', 'password' => 'secret123']);
        $this->dueno->forceFill(['is_superadmin' => true])->save();
    }

    private function poner(string $key, bool $activo): void
    {
        Sanctum::actingAs($this->dueno);
        $this->postJson("/api/superadmin/empresas/{$this->empresa->id}/modulos/toggle", ['modulo_key' => $key, 'activo' => $activo])->assertOk();
        Sanctum::actingAs($this->user);
    }

    public function test_vienen_prendidos_y_siguen_a_su_modulo(): void
    {
        $this->assertEqualsCanonicalizing(
            ['pos', 'productos', 'categorias', 'reportes', 'inventario', 'marcas', 'promociones', 'reparto'],
            $this->empresa->modulosActivos(),
        );
        $this->poner('productos', false);
        $this->assertEqualsCanonicalizing(['pos', 'categorias', 'reportes', 'marcas', 'reparto'], $this->empresa->modulosActivos());
        Sanctum::actingAs($this->dueno);
        $lista = collect($this->getJson('/api/superadmin/empresas')->assertOk()->json('data'));
        $this->assertSame(5, $lista->firstWhere('id', $this->empresa->id)['modulos_count']);
    }

    public function test_apagado_bloquea_la_pantalla_y_se_puede_volver_a_prender(): void
    {
        Promocion::create(['nombre' => '3x2', 'tipo' => 'nxm', 'lleva' => 3, 'paga' => 2, 'aplica_a' => 'todo', 'fecha_inicio' => Fechas::hoy()]);
        $pantallas = [
            'inventario' => '/api/inventario/movimientos', 'promociones' => '/api/promociones', 'reparto' => '/api/reparto/apartados',
        ];
        Sanctum::actingAs($this->user);
        $this->getJson('/api/promociones/pos')->assertOk()->assertJsonCount(1);
        foreach ($pantallas as $key => $url) {
            $this->getJson($url)->assertOk();
            $this->poner($key, false);
            $this->getJson($url)->assertForbidden();
            $this->assertNotContains($key, $this->getJson('/api/auth/me')->assertOk()->json('user.modulos_habilitados'));
        }
        // Apagadas, el POS deja de aplicarlas.
        $this->getJson('/api/promociones/pos')->assertOk()->assertJsonCount(0);
        // Con Inventario apagado el POS sigue pudiendo anotar lo que pidieron y no había.
        $this->getJson('/api/inventario/negados')->assertOk();
        $this->poner('marcas', false);
        $this->postJson('/api/marcas', ['nombre' => 'Bic'])->assertForbidden();

        $this->poner('promociones', true);
        $this->getJson('/api/promociones')->assertOk();
        $this->getJson('/api/promociones/pos')->assertOk()->assertJsonCount(1);
    }

    public function test_cambiar_de_plan_no_los_toca(): void
    {
        $this->poner('reparto', false);
        $plan = Plan::query()->create(['nombre' => 'Pro', 'precio_mensual' => 999, 'tipo' => 'manual', 'activo' => true, 'modulos' => ['pos', 'productos', 'reportes']]);
        Sanctum::actingAs($this->dueno);
        $this->postJson("/api/superadmin/empresas/{$this->empresa->id}/asignar-plan", ['plan_id' => $plan->id])->assertOk();
        $this->assertEqualsCanonicalizing(['pos', 'productos', 'reportes', 'inventario', 'promociones'], $this->empresa->modulosActivos());
    }

    public function test_al_crear_un_negocio_lo_que_no_se_elige_queda_apagado(): void
    {
        $this->empresa->modulos()->delete();
        $this->empresa->guardarModulos(['pos', 'productos', 'promociones']);
        $this->assertEqualsCanonicalizing(['pos', 'productos', 'promociones'], $this->empresa->modulosActivos());
    }
}
