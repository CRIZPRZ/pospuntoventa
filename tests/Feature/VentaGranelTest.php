<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Empresa;
use App\Models\InventarioMovimiento;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\VentaTicketWhatsAppMessage;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Venta a granel: kg, litro y metro aceptan fracciones; por pieza, solo enteros. */
class VentaGranelTest extends TestCase
{
    use RefreshDatabase;

    private Producto $jamon;
    private Producto $refresco;

    protected function setUp(): void
    {
        parent::setUp();
        $empresa = Empresa::query()->create(['nombre' => 'Cremería', 'slug' => 'crema', 'email' => 'crema@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
        app()->instance('tenant_id', $empresa->id);
        foreach (['productos', 'ventas', 'inventario', 'reportes', 'pos', 'categorias'] as $m) {
            $empresa->modulos()->create(['modulo_key' => $m, 'activo' => true]);
        }
        $user = User::query()->create(['name' => 'Caja', 'email' => 'crema-caja@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        $permisos = ['realizar ventas', 'cancelar ventas', 'ver ventas', 'ver productos', 'gestionar productos', 'registrar entradas', 'ver inventario', 'ver reportes'];
        foreach ($permisos as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $user->givePermissionTo($permisos);
        Sanctum::actingAs($user);
        Caja::query()->create(['empresa_id' => $empresa->id, 'user_id' => $user->id, 'fondo_inicial' => 500, 'estado' => 'abierta', 'abierta_at' => now()]);
        $this->jamon = Producto::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Jamón', 'codigo_barras' => '00012', 'unidad' => 'kg', 'precio' => 180, 'precio_compra' => 100, 'stock' => 5.5, 'control_stock' => true]);
        $this->refresco = Producto::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Refresco', 'precio' => 20, 'stock' => 10, 'control_stock' => true]);
    }

    private function vender(float $cantidad, ?Producto $p = null)
    {
        return $this->postJson('/api/ventas', ['tipo_pago' => 'efectivo', 'items' => [['producto_id' => ($p ?? $this->jamon)->id, 'cantidad' => $cantidad]]]);
    }

    public function test_vende_por_peso_y_cancela(): void
    {
        $id = $this->vender(1.25)->assertCreated()->json('id');
        $venta = Venta::with('items')->findOrFail($id);
        $this->assertSame('225.00', $venta->total);
        $this->assertSame(1.25, $venta->items[0]->cantidad);
        $this->assertSame('kg', $venta->items[0]->unidad);
        $this->assertSame(4.25, $this->jamon->fresh()->stock);

        $mov = InventarioMovimiento::latest('id')->first();
        $this->assertSame([-1.25, 5.5, 4.25], [$mov->cantidad, $mov->stock_antes, $mov->stock_despues]);

        $this->assertStringContainsString('Jamón × 1.25 kg', implode("\n", VentaTicketWhatsAppMessage::build($venta, 'Cremería')));

        $this->postJson("/api/ventas/{$id}/cancelar", ['motivo' => 'x'])->assertOk();
        $this->assertSame(5.5, $this->jamon->fresh()->stock);
    }

    public function test_por_importe_cobra_exacto_y_se_devuelve_en_partes(): void
    {
        // $50 de jamón a $180 el kilo.
        $id = $this->vender(0.27778)->assertCreated()->json('id');
        $venta = Venta::with('items')->findOrFail($id);
        $this->assertSame('50.00', $venta->total);
        $this->assertSame(5.222, $this->jamon->fresh()->stock);

        $item = $venta->items[0]->id;
        $devolver = fn (float $n) => $this->postJson("/api/ventas/{$id}/devolucion", ['metodo' => 'efectivo', 'items' => [['id' => $item, 'cantidad' => $n]]]);
        $devolver(0.5)->assertStatus(422);
        $this->assertEquals(-18, $devolver(0.1)->assertCreated()->json('total'));
        // En pantalla quedan 0.178: es todo lo que falta.
        $this->assertEquals(-32, $devolver(0.178)->assertCreated()->json('total'));
        $this->assertSame(5.5, $this->jamon->fresh()->stock);
        $devolver(0.01)->assertStatus(422);
    }

    public function test_por_pieza_no_acepta_fracciones(): void
    {
        $this->vender(1.5, $this->refresco)->assertStatus(422)->assertJsonFragment(['message' => 'Refresco se vende por pieza: la cantidad debe ser un número entero.']);
        $this->postJson('/api/ventas', ['tipo_pago' => 'efectivo', 'items' => [['nombre' => 'Bolsa', 'precio_unitario' => 5, 'cantidad' => 1.5]]])->assertStatus(422);
        $this->postJson("/api/productos/{$this->refresco->id}/agregar-stock", ['cantidad' => 0.5])->assertStatus(422);
        $this->postJson('/api/inventario/entradas', ['items' => [['producto_id' => $this->refresco->id, 'cantidad' => 2.5]]])->assertStatus(422);
        $this->assertSame(10, $this->refresco->fresh()->stock);
        $this->vender(5.501)->assertStatus(422); // no alcanza
        $this->vender(0)->assertStatus(422);
    }

    public function test_entradas_ajuste_y_kardex_con_fraccion(): void
    {
        $this->postJson('/api/inventario/entradas', ['items' => [['producto_id' => $this->jamon->id, 'cantidad' => 2.75, 'costo_unitario' => 100]]])
            ->assertCreated();
        $this->assertSame(8.25, $this->jamon->fresh()->stock);
        $this->postJson('/api/inventario/ajuste', ['producto_id' => $this->jamon->id, 'existencia' => 8.1, 'motivo' => 'Conteo'])->assertOk();
        $this->getJson("/api/inventario/productos/{$this->jamon->id}/kardex")->assertOk()
            ->assertJsonPath('resumen.stock', 8.1)->assertJsonPath('resumen.salidas', 0.15)->assertJsonPath('producto.unidad', 'kg');
    }

    public function test_reportes_suman_fracciones(): void
    {
        $this->vender(0.5);
        $this->vender(0.25);
        $hoy = Fechas::hoy();
        $this->getJson("/api/reportes/general?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertOk()->assertJsonPath('ventas.unidades', 0.75);
        $this->getJson("/api/reportes/productos-top?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertOk()->assertJsonPath('0.vendidos', 0.75);
    }

    public function test_cambiar_como_se_vende(): void
    {
        $datos = ['nombre' => 'Jamón', 'precio' => 180];
        // Quedan 5.5 kg: no pueden ser 5.5 piezas.
        $this->putJson("/api/productos/{$this->jamon->id}", $datos + ['unidad' => 'pieza'])->assertStatus(422);
        $this->putJson("/api/productos/{$this->jamon->id}", $datos + ['unidad' => 'caja'])->assertStatus(422);
        $this->putJson("/api/productos/{$this->jamon->id}", $datos)->assertOk()->assertJsonPath('unidad', 'kg')->assertJsonPath('stock', 5.5);
        $this->putJson("/api/productos/{$this->refresco->id}", ['nombre' => 'Refresco', 'precio' => 20, 'unidad' => 'litro'])->assertOk();

        $this->postJson('/api/kits', ['nombre' => 'Kit', 'precio' => 50, 'componentes' => [['producto_id' => $this->jamon->id, 'cantidad' => 2]]])->assertStatus(422);
    }

    public function test_etiqueta_de_bascula_encuentra_el_producto_a_granel(): void
    {
        Producto::query()->create(['empresa_id' => app('tenant_id'), 'nombre' => 'Pieza 12', 'codigo_barras' => '12', 'precio' => 1, 'stock' => 1]);
        $r = $this->getJson('/api/productos?bascula=00012')->assertOk();
        $this->assertSame([$this->jamon->id], array_column($r->json('data'), 'id'));
    }

    public function test_importar_a_granel(): void
    {
        $r = $this->postJson('/api/productos/importar', ['productos' => [
            ['fila' => 2, 'nombre' => 'Queso', 'precio' => 150, 'stock' => 3.4, 'unidad' => 'Kilos'],
            ['fila' => 3, 'nombre' => 'Leche', 'precio' => 25, 'stock' => 3.4],
            ['fila' => 4, 'nombre' => 'Jamón', 'codigo_barras' => '12', 'stock' => 6.25],
        ]])->assertSuccessful();
        $queso = Producto::where('nombre', 'Queso')->first();
        $this->assertSame(['kg', 3.4], [$queso->unidad, $queso->stock]);
        $this->assertNull(Producto::where('nombre', 'Leche')->first());
        $this->assertSame(6.25, $this->jamon->fresh()->stock);

        $id = \App\Models\ImportacionProducto::latest('id')->value('id');
        $this->postJson("/api/importaciones-productos/{$id}/revertir")->assertSuccessful();
        $this->assertNull(Producto::where('nombre', 'Queso')->first());
        $this->assertSame(5.5, $this->jamon->fresh()->stock);
    }

    public function test_factura_en_kilos_por_lo_cobrado(): void
    {
        $venta = Venta::with('items.producto')->findOrFail($this->vender(0.27778)->json('id'));
        $metodo = new \ReflectionMethod(\App\Http\Controllers\Api\FacturacionController::class, 'buildNormalizedInvoice');
        $args = array_map(fn ($p) => match ($p->getName()) {
            'venta' => $venta, 'config' => ['pos' => ['impuesto' => 0]], 'receptor' => [], default => $p->isDefaultValueAvailable() ? $p->getDefaultValue() : (((string) $p->getType()) === 'array' ? [] : ''),
        }, $metodo->getParameters());
        $item = $metodo->invokeArgs(app(\App\Http\Controllers\Api\FacturacionController::class), $args)['items'][0];
        $this->assertSame(['KGM', 'Kilogramo', 0.27778, 50.0], [$item['clave_unidad'], $item['unidad'], $item['cantidad'], $item['importe']]);
    }

    public function test_importar_no_cambia_la_unidad_si_no_se_reconoce(): void
    {
        $this->postJson('/api/productos/importar', ['productos' => [['fila' => 2, 'nombre' => 'Jamón', 'codigo_barras' => '12', 'unidad' => '10']]])->assertSuccessful();
        $this->assertSame('kg', $this->jamon->fresh()->unidad);
    }
}
