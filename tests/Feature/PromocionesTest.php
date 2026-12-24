<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Alta de promociones y con cuál se vendió cada partida. El cálculo vive en el POS. */
class PromocionesTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = $this->empresa('promo');
        app()->instance('tenant_id', $this->empresa->id);
        $this->user = User::query()->create(['name' => 'Caja', 'email' => 'promo-caja@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        foreach (['realizar ventas', 'cancelar ventas', 'gestionar promociones'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $this->user->givePermissionTo(['realizar ventas', 'cancelar ventas']);
        Sanctum::actingAs($this->user);
    }

    private function empresa(string $slug): Empresa
    {
        return Empresa::query()->create(['nombre' => $slug, 'slug' => $slug, 'email' => "{$slug}@example.test", 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
    }

    private function datos(array $d = []): array
    {
        return $d + ['nombre' => '3x2 labiales', 'tipo' => 'nxm', 'lleva' => 3, 'paga' => 2, 'aplica_a' => 'todo', 'fecha_inicio' => Fechas::hoy()];
    }

    public function test_administrar_pide_permiso_pero_el_cajero_puede_usarlas(): void
    {
        $this->postJson('/api/promociones', $this->datos())->assertForbidden();
        $this->getJson('/api/promociones')->assertForbidden();
        $promo = Promocion::create($this->datos());
        Promocion::create($this->datos(['nombre' => 'Pausada', 'activo' => false]));
        $this->getJson('/api/promociones/pos')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $promo->id)->assertJsonPath('0.fecha_inicio', Fechas::hoy());
    }

    public function test_validaciones_y_edicion(): void
    {
        $this->user->givePermissionTo('gestionar promociones');
        $this->postJson('/api/promociones', $this->datos(['paga' => 3]))->assertStatus(422);
        $this->postJson('/api/promociones', $this->datos(['aplica_a' => 'categorias']))->assertStatus(422);
        $this->postJson('/api/promociones', $this->datos(['tipo' => 'porcentaje']))->assertStatus(422);
        $this->postJson('/api/promociones', $this->datos(['fecha_fin' => '2020-01-01']))->assertStatus(422);
        $otra = $this->empresa('otra');
        $ajena = Categoria::withoutGlobalScopes()->create(['empresa_id' => $otra->id, 'nombre' => 'Ajena']);
        $this->postJson('/api/promociones', $this->datos(['aplica_a' => 'categorias', 'ids' => [$ajena->id]]))->assertStatus(422);

        $cat = Categoria::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Labiales']);
        $id = $this->postJson('/api/promociones', $this->datos(['aplica_a' => 'categorias', 'ids' => [$cat->id]]))->assertCreated()->json('id');
        $this->getJson('/api/promociones')->assertOk()->assertJsonPath('0.objetivos.0.nombre', 'Labiales');
        $this->putJson("/api/promociones/{$id}", $this->datos(['tipo' => 'porcentaje', 'porcentaje' => 20]))->assertOk()
            ->assertJsonPath('lleva', null)->assertJsonPath('ids', null);
        $this->patchJson("/api/promociones/{$id}/toggle")->assertOk()->assertJsonPath('activo', false);

        app()->instance('tenant_id', $otra->id);
        $this->assertSame(0, Promocion::count());
    }

    public function test_descuento_por_monto_de_compra(): void
    {
        $this->user->givePermissionTo('gestionar promociones');
        $d = ['nombre' => 'Compra grande', 'tipo' => 'compra_minima', 'lleva' => null, 'paga' => null, 'minimo' => 500];
        $this->postJson('/api/promociones', $this->datos($d))->assertStatus(422);
        $this->postJson('/api/promociones', $this->datos($d + ['porcentaje' => 10, 'monto' => 50]))->assertStatus(422);
        $this->postJson('/api/promociones', $this->datos($d + ['monto' => 500]))->assertStatus(422);
        $this->postJson('/api/promociones', $this->datos(['minimo' => null, 'monto' => 50] + $d))->assertStatus(422);
        $id = $this->postJson('/api/promociones', $this->datos($d + ['monto' => 50]))->assertCreated()->json('id');
        $this->putJson("/api/promociones/{$id}", $this->datos($d + ['porcentaje' => 10]))->assertOk()
            ->assertJsonPath('monto', null)->assertJsonPath('porcentaje', 10)->assertJsonPath('minimo', 500);

        // Las cajas con una versión anterior no la reciben: su POS falla con un tipo que no conoce.
        $this->getJson('/api/promociones/pos')->assertOk()->assertJsonCount(0);
        $this->getJson('/api/promociones/pos?compra_minima=1')->assertOk()->assertJsonCount(1)->assertJsonPath('0.minimo', 500);
    }

    public function test_la_venta_guarda_la_promocion_y_la_devolucion_regresa_lo_pagado(): void
    {
        $this->user->givePermissionTo('gestionar promociones');
        Caja::query()->create(['empresa_id' => $this->empresa->id, 'user_id' => $this->user->id, 'estado' => 'abierta', 'fondo_inicial' => 500, 'abierta_at' => now()]);
        $p = Producto::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Labial', 'precio' => 30, 'stock' => 10]);
        $promo = Promocion::create($this->datos());
        $ajena = Promocion::withoutGlobalScopes()->create($this->datos(['empresa_id' => $this->empresa('otra')->id]));

        $venta = $this->postJson('/api/ventas', ['tipo_pago' => 'efectivo', 'descuento' => 30, 'total' => 90, 'items' => [
            ['producto_id' => $p->id, 'cantidad' => 3, 'precio_unitario' => 30, 'descuento' => 30, 'promocion_id' => $promo->id],
            ['producto_id' => $p->id, 'cantidad' => 1, 'precio_unitario' => 30, 'promocion_id' => $ajena->id],
        ]])->assertCreated()->assertJsonPath('items.0.promocion', '3x2 labiales')->assertJsonPath('items.1.promocion_id', null)->json();
        $this->assertStringContainsString('3x2 labiales', view('ticket.venta', $this->datosTicket($venta['id']))->render());

        // Una de las tres: se regresa su parte de lo pagado ($60 / 3), no el precio de lista.
        $this->postJson("/api/ventas/{$venta['id']}/devolucion", ['items' => [['id' => $venta['items'][0]['id'], 'cantidad' => 1]], 'metodo' => 'efectivo'])
            ->assertCreated()->assertJsonPath('total', '-20.00');
        $this->getJson('/api/promociones')->assertJsonPath('0.piezas', 2)->assertJsonPath('0.vendido', 40);

        // Borrada la promoción, la venta conserva el nombre.
        $this->deleteJson("/api/promociones/{$promo->id}")->assertOk();
        $item = Venta::find($venta['id'])->items()->first();
        $this->assertSame([null, '3x2 labiales'], [$item->promocion_id, $item->promocion]);
    }

    private function datosTicket(int $id): array
    {
        return ['venta' => Venta::with(['items', 'pagos', 'user', 'cliente'])->find($id), 'config' => [], 'empresa' => $this->empresa, 'logoUrl' => null, 'documentos' => []];
    }
}
