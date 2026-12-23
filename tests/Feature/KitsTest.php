<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\ProductoCambio;
use App\Models\User;
use App\Models\Venta;
use App\Services\InventarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Kits: se venden como un producto, pero las existencias salen de sus piezas. */
class KitsTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Producto $labial;
    private Producto $rubor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = $this->empresa('kits');
        app()->instance('tenant_id', $this->empresa->id);
        $user = User::query()->create(['name' => 'Caja', 'email' => 'kits@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        foreach (['realizar ventas', 'cancelar ventas', 'ver productos', 'gestionar productos', 'ver reportes'] as $p) {
            Permission::findOrCreate($p, 'web');
            $user->givePermissionTo($p);
        }
        Sanctum::actingAs($user);
        Caja::query()->create(['empresa_id' => $this->empresa->id, 'user_id' => $user->id, 'estado' => 'abierta', 'fondo_inicial' => 1000, 'abierta_at' => now()]);
        $this->labial = $this->producto('Labial', 60, 20, 10);
        $this->rubor = $this->producto('Rubor', 50, 15, 5);
    }

    private function empresa(string $slug): Empresa
    {
        return Empresa::query()->create(['nombre' => $slug, 'slug' => $slug, 'email' => "{$slug}@example.test", 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
    }

    private function producto(string $nombre, float $precio, float $costo, int $stock): Producto
    {
        return Producto::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => $nombre, 'precio' => $precio, 'precio_compra' => $costo, 'stock' => $stock, 'activo' => true, 'control_stock' => true]);
    }

    private function datos(array $d = []): array
    {
        return $d + ['nombre' => 'Kit regalo', 'precio' => 150, 'codigo_barras' => 'KIT1', 'componentes' => [
            ['producto_id' => $this->labial->id, 'cantidad' => 2], ['producto_id' => $this->rubor->id, 'cantidad' => 1],
        ]];
    }

    private function crear(): int
    {
        return $this->postJson('/api/kits', $this->datos())->assertCreated()->json('id');
    }

    private function vender(array $items)
    {
        return $this->postJson('/api/ventas', ['tipo_pago' => 'efectivo', 'items' => $items]);
    }

    private function existencias(): array
    {
        return [$this->labial->fresh()->stock, $this->rubor->fresh()->stock];
    }

    public function test_el_kit_calcula_cuantos_alcanzan_y_su_costo_sin_contarse_en_el_inventario(): void
    {
        $id = $this->crear();
        $this->getJson('/api/productos?q=KIT1')->assertOk()->assertJsonPath('data.0.stock', 5)
            ->assertJsonPath('data.0.precio_compra', '55.00')->assertJsonPath('data.0.componentes.0.nombre', 'Labial');
        $this->assertSame(0, (int) DB::table('productos')->where('id', $id)->value('stock'));
        $this->getJson('/api/productos?kits=sin')->assertJsonCount(2, 'data');
        $this->getJson('/api/productos?stock=sin_stock')->assertJsonCount(0, 'data');
        $hoy = \App\Support\Fechas::hoy();
        $this->getJson("/api/reportes/general?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertOk()->assertJsonPath('inventario.valor_costo', 275);
    }

    public function test_vender_devolver_y_cancelar_mueve_las_piezas(): void
    {
        $id = $this->crear();
        $venta = $this->vender([['producto_id' => $id, 'cantidad' => 3, 'precio_unitario' => 150]])->assertCreated()
            ->assertJsonPath('items.0.costo_unitario', '55.00')->json();
        $this->assertSame([4, 2], $this->existencias());
        $this->assertDatabaseHas('inventario_movimientos', ['producto_id' => $this->labial->id, 'tipo' => 'venta', 'cantidad' => -6, 'nota' => 'En el kit Kit regalo']);

        $registrada = Venta::with(['items', 'pagos', 'user', 'cliente'])->find($venta['id']);
        $html = view('ticket.venta', ['venta' => $registrada, 'config' => [], 'empresa' => $this->empresa, 'logoUrl' => null, 'documentos' => []])->render();
        $this->assertStringContainsString('2 x Labial', $html);
        $this->assertSame(['2 x Labial', '1 x Rubor'], $registrada->items[0]->contenidoKit());

        // Cambiar el kit después no cambia lo que se regresa de esa venta.
        $this->putJson("/api/kits/{$id}", $this->datos(['componentes' => [['producto_id' => $this->rubor->id, 'cantidad' => 4]]]))->assertOk();
        $this->assertSame('2 × Labial, 1 × Rubor', ProductoCambio::where('producto_id', $id)->latest('id')->first()->cambios[0]['antes']);
        $this->postJson("/api/ventas/{$venta['id']}/devolucion", ['items' => [['id' => $venta['items'][0]['id'], 'cantidad' => 1]], 'metodo' => 'efectivo'])
            ->assertCreated()->assertJsonPath('total', '-150.00');
        $this->assertSame([6, 3], $this->existencias());

        $this->putJson("/api/kits/{$id}", $this->datos())->assertOk();
        $otra = $this->vender([['producto_id' => $id, 'cantidad' => 1, 'precio_unitario' => 150]])->assertCreated()->json('id');
        $this->assertSame([4, 2], $this->existencias());
        $this->postJson("/api/ventas/{$otra}/cancelar", ['motivo' => 'Error'])->assertOk();
        $this->assertSame([6, 3], $this->existencias());
    }

    public function test_no_vende_mas_de_lo_que_hay_sumando_suelto_y_kit(): void
    {
        $id = $this->crear();
        $this->vender([['producto_id' => $id, 'cantidad' => 4, 'precio_unitario' => 150], ['producto_id' => $this->rubor->id, 'cantidad' => 2, 'precio_unitario' => 50]])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Stock insuficiente para Rubor']);
        $this->assertSame([10, 5], $this->existencias());
        $this->vender([['producto_id' => $id, 'cantidad' => 4, 'precio_unitario' => 150], ['producto_id' => $this->rubor->id, 'cantidad' => 1, 'precio_unitario' => 50]])->assertCreated();
        $this->assertSame([2, 0], $this->existencias());
    }

    public function test_un_kit_no_se_surte_ni_se_ajusta_y_sus_piezas_no_se_borran(): void
    {
        $id = $this->crear();
        $this->postJson("/api/productos/{$id}/agregar-stock", ['cantidad' => 1])->assertStatus(422);
        $this->postJson('/api/inventario/ajuste', ['producto_id' => $id, 'existencia' => 5, 'motivo' => 'x'])->assertStatus(422);
        $this->postJson('/api/inventario/entradas', ['items' => [['producto_id' => $id, 'cantidad' => 5]]])->assertStatus(422);
        $this->putJson("/api/productos/{$id}", ['nombre' => 'x', 'precio' => 1])->assertStatus(422);
        $this->deleteJson("/api/productos/{$this->labial->id}")->assertStatus(422);
        // Aunque otro proceso intente darle existencias (Excel, sincronizaciones).
        InventarioService::con(['tipo' => 'importacion'], fn () => Producto::find($id)->update(['stock' => 50, 'precio' => 140]));
        $this->assertSame([0, '140.00'], [(int) Producto::find($id)->stock, Producto::find($id)->precio]);

        $this->deleteJson("/api/productos/{$id}")->assertOk();
        $this->deleteJson("/api/productos/{$this->labial->id}")->assertOk(); // el kit ya no existe
    }

    public function test_validaciones(): void
    {
        $id = $this->crear();
        $this->postJson('/api/kits', $this->datos())->assertStatus(422); // código repetido
        $con = fn (array $c) => $this->postJson('/api/kits', $this->datos(['codigo_barras' => null, 'componentes' => $c]))->assertStatus(422);
        $con([]);
        $con([['producto_id' => $this->labial->id, 'cantidad' => 1]]);
        $con([['producto_id' => $id, 'cantidad' => 2]]); // kit dentro de kit
        $ajeno = Producto::withoutGlobalScopes()->create(['empresa_id' => $this->empresa('otra')->id, 'nombre' => 'Ajeno', 'precio' => 1, 'stock' => 1]);
        $con([['producto_id' => $ajeno->id, 'cantidad' => 2]]);
    }
}
