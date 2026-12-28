<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Catálogo ligero que el POS guarda en el equipo para escanear sin esperar al servidor. */
class CatalogoPosTest extends TestCase
{
    use RefreshDatabase;

    protected bool $cuentasCuadran = false; // pone saldos y existencias a mano

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = $this->empresa('uno');
        app()->instance('tenant_id', $this->empresa->id);
        $user = User::query()->create(['name' => 'Caja', 'email' => 'cat@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        foreach (['ver productos', 'gestionar productos'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $user->givePermissionTo('ver productos', 'gestionar productos');
        Sanctum::actingAs($user);
    }

    private function empresa(string $slug): Empresa
    {
        return Empresa::query()->create(['nombre' => $slug, 'slug' => $slug, 'email' => "$slug@example.test", 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
    }

    private function producto(array $datos = []): Producto
    {
        return Producto::query()->create($datos + ['empresa_id' => $this->empresa->id, 'nombre' => 'Refresco', 'precio' => 20, 'precio_compra' => 12, 'stock' => 5, 'activo' => true]);
    }

    public function test_trae_lo_vendible_sin_costos_ni_productos_de_otro_negocio(): void
    {
        $a = $this->producto(['codigo_barras' => '750', 'precio_mayoreo' => 15, 'mayoreo_desde' => 6]);
        $this->producto(['activo' => false]);
        $this->producto()->delete();
        $this->producto(['empresa_id' => $this->empresa('dos')->id]);

        $r = $this->getJson('/api/productos/catalogo-pos')->assertOk()->assertJsonCount(1, 'productos')
            ->assertJsonPath('productos.0.id', $a->id)->assertJsonPath('productos.0.mayoreo_minimo', 6)->assertJsonPath('siguiente', null);
        $this->assertArrayNotHasKey('precio_compra', $r->json('productos.0'));
    }

    public function test_despues_solo_trae_los_cambios_y_lo_que_ya_no_se_vende(): void
    {
        [$igual, $precio, $vendido, $borrado, $apagado] = [$this->producto(), $this->producto(), $this->producto(), $this->producto(), $this->producto()];
        $this->travel(5)->minutes();
        $hora = $this->getJson('/api/productos/catalogo-pos')->json('hora');

        $this->travel(1)->minutes();
        $precio->update(['precio' => 25]);
        $vendido->decrement('stock', 2);
        $borrado->delete();
        $apagado->update(['activo' => false]);

        $r = $this->getJson("/api/productos/catalogo-pos?desde={$hora}")->assertOk();
        $this->assertEquals([$precio->id => 5, $vendido->id => 3], collect($r->json('productos'))->pluck('stock', 'id')->all());
        $this->assertEquals([$borrado->id, $apagado->id], $r->json('quitar'));
        $this->assertNotContains($igual->id, collect($r->json('productos'))->pluck('id'));
    }

    public function test_un_kit_se_manda_siempre_porque_depende_de_sus_piezas(): void
    {
        [$a, $b] = [$this->producto(['stock' => 10]), $this->producto(['nombre' => 'Vaso', 'stock' => 10])];
        $kit = $this->postJson('/api/kits', ['nombre' => 'Combo', 'precio' => 30, 'componentes' => [['producto_id' => $a->id, 'cantidad' => 1], ['producto_id' => $b->id, 'cantidad' => 2]]]);
        $kit->assertSuccessful();
        $id = Producto::where('es_kit', true)->value('id');
        $this->travel(5)->minutes();
        $hora = now()->timestamp;
        $this->travel(1)->minutes();
        $b->decrement('stock', 6);

        $r = collect($this->getJson("/api/productos/catalogo-pos?desde={$hora}")->assertOk()->json('productos'))->keyBy('id');
        $this->assertSame(2, $r[$id]['stock']);
        $this->assertCount(2, $r[$id]['componentes']);
    }

    public function test_un_catalogo_grande_llega_en_partes_sin_repetir(): void
    {
        $filas = array_map(fn ($i) => ['empresa_id' => $this->empresa->id, 'nombre' => "P$i", 'precio' => 1, 'stock' => 1, 'activo' => true, 'created_at' => now(), 'updated_at' => now()], range(1, 1001));
        foreach (array_chunk($filas, 100) as $parte) {
            Producto::query()->insert($parte);
        }
        $una = $this->getJson('/api/productos/catalogo-pos')->assertJsonCount(1000, 'productos');
        $dos = $this->getJson('/api/productos/catalogo-pos?despues=' . $una->json('siguiente'))->assertJsonCount(1, 'productos')->assertJsonPath('siguiente', null);
        $this->assertCount(1001, collect($una->json('productos'))->concat($dos->json('productos'))->pluck('id')->unique());
    }

    public function test_mas_vendidos_da_prioridad_a_lo_que_no_se_puede_escanear(): void
    {
        [$refresco, $pan, $jamon, $viejo, $apagado, $cancelado] = [
            $this->producto(['codigo_barras' => '750']), $this->producto(['nombre' => 'Pan']), $this->producto(['nombre' => 'Jamón', 'unidad' => 'kg', 'codigo_barras' => '12']),
            $this->producto(), $this->producto(['activo' => false]), $this->producto(),
        ];
        $vender = function (Producto $p, int $veces, array $venta = []) {
            foreach (range(1, $veces) as $_) {
                $v = Venta::query()->forceCreate($venta + ['empresa_id' => $this->empresa->id, 'user_id' => auth()->id(), 'subtotal' => 1, 'total' => 1, 'tipo_pago' => 'efectivo', 'estado' => 'completada']);
                $v->items()->create(['producto_id' => $p->id, 'nombre_producto' => $p->nombre, 'precio_unitario' => 1, 'cantidad' => 1, 'subtotal' => 1]);
            }
        };
        $vender($refresco, 5);
        $vender($pan, 3); // 9
        $vender($jamon, 2); // 6
        $vender($viejo, 9, ['created_at' => now()->subDays(40)]);
        $vender($apagado, 9);
        $vender($cancelado, 9, ['estado' => 'cancelada']);

        $this->getJson('/api/productos/mas-vendidos')->assertOk()->assertExactJson(['ids' => [$pan->id, $jamon->id, $refresco->id]]);
    }
}
