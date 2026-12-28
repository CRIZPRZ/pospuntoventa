<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Entregar un pedido registra su venta sin contar el dinero dos veces. */
class PedidoEntregaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $ana;
    private Producto $vela;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't', 'email' => 't@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addYear()]);
        app()->instance('tenant_id', $this->empresa->id);
        $this->ana = User::query()->create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        foreach (['ver pedidos', 'gestionar pedidos', 'ver cortes', 'ver ventas', 'cancelar ventas', 'ver reportes'] as $p) {
            $this->ana->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        Sanctum::actingAs($this->ana);
        Caja::query()->create(['user_id' => $this->ana->id, 'fondo_inicial' => 1000, 'total_efectivo' => 0, 'abierta_at' => now(), 'estado' => 'abierta']);
        $this->vela = Producto::query()->create(['nombre' => 'Vela', 'precio' => 50, 'precio_compra' => 20, 'stock' => 10]);
    }

    /** Pastel escrito a mano ($400) + 2 velas del catálogo ($100) = $500. */
    private function pedir(array $extra = []): int
    {
        return $this->postJson('/api/pedidos', $extra + [
            'nombre_cliente' => 'Luis', 'fecha' => Fechas::hoy(),
            'items' => [
                ['descripcion' => 'Pastel', 'cantidad' => 1, 'precio_unitario' => 400],
                ['producto_id' => $this->vela->id, 'descripcion' => 'Vela', 'cantidad' => 2, 'precio_unitario' => 50],
            ],
        ])->assertCreated()->json('id');
    }

    private function entregar(int $id, array $datos = [])
    {
        return $this->postJson("/api/pedidos/{$id}/entregar", $datos);
    }

    private function esperado(): float
    {
        return (float) $this->getJson('/api/caja/actual')->assertOk()->json('efectivo_esperado');
    }

    private function stock(): float
    {
        return (float) $this->vela->fresh()->stock;
    }

    public function test_entregar_cobra_lo_que_falta_y_registra_la_venta_una_sola_vez(): void
    {
        $id = $this->pedir(['anticipo' => ['monto' => 200, 'metodo_pago' => 'efectivo']]);
        $this->assertSame(0, Venta::query()->count());
        $this->assertEquals(10, $this->stock());
        $this->entregar($id)->assertStatus(422)->assertJsonPath('message', 'Faltan $300.00 por cobrar antes de entregarlo.');

        $r = $this->entregar($id, ['pago' => ['monto' => 300, 'metodo_pago' => 'tarjeta']])->assertOk()->assertJsonPath('status', 'entregado');
        $venta = Venta::query()->with('items', 'pagos')->sole();
        $this->assertSame($venta->folio, $r->json('venta.folio'));
        $this->assertEquals([500, 500, 0, 'anticipo', null], [$venta->total, $venta->subtotal, $venta->impuesto, $venta->tipo_pago, $venta->caja_id]);
        $this->assertSame([null, $this->vela->id], $venta->items->sortBy('id')->pluck('producto_id')->all());
        $this->assertEquals(8, $this->stock());
        $this->assertEquals(1200, $this->esperado()); // solo el anticipo en efectivo

        // No se repite, ni se cobra o cambia un pedido que ya es una venta.
        $this->entregar($id)->assertStatus(422);
        $this->patchJson("/api/pedidos/{$id}/status", ['status' => 'pendiente'])->assertStatus(422);
        $this->postJson("/api/pedidos/{$id}/pagos", ['monto' => 1, 'metodo_pago' => 'efectivo', 'devolver' => true])->assertStatus(422);

        $hoy = Fechas::hoy();
        $corte = $this->getJson('/api/cortes/hoy')->assertOk();
        $this->assertEquals([0, 500, 500, 1200], [$corte->json('ventas_contado.efectivo'), $corte->json('ventas_contado.pedidos'), $corte->json('ventas_totales'), $corte->json('dinero_caja.total')]);
        $periodo = $this->getJson("/api/cortes/periodo?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertOk();
        $this->assertEquals([500, 500, 200], [$periodo->json('pedidos'), $periodo->json('ventas_totales'), $periodo->json('efectivo_neto')]);
        $general = $this->getJson("/api/reportes/general?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertOk();
        $this->assertEquals([1, 500, 500, 0], [$general->json('ventas.total'), $general->json('ventas.ingresos'), $general->json('por_pago.anticipo'), $general->json('por_pago.efectivo')]);
        // La factura lleva la forma de pago con la que más se cobró.
        $this->assertSame('tarjeta', $venta->metodoPrincipal());
        $this->get('/t/' . $venta->ticket_token)->assertOk();
        $this->getJson("/api/ventas/{$venta->id}")->assertOk()->assertJsonPath('pedido.folio', 'PED-0001');
    }

    public function test_sin_existencias_no_se_entrega_ni_se_cobra(): void
    {
        $id = $this->pedir();
        $this->vela->update(['stock' => 1]);
        $this->entregar($id, ['pago' => ['monto' => 500, 'metodo_pago' => 'efectivo']])->assertStatus(422)->assertJsonPath('message', 'Stock insuficiente para Vela');
        $this->assertSame([0, 0, 'pendiente'], [Venta::query()->count(), Pedido::find($id)->pagos()->count(), Pedido::find($id)->status]);
        $this->assertEquals(1000, $this->esperado());
    }

    public function test_cancelar_la_venta_regresa_el_pedido_a_listo_con_su_dinero(): void
    {
        $id = $this->pedir(['anticipo' => ['monto' => 500, 'metodo_pago' => 'efectivo']]);
        $this->entregar($id)->assertOk();
        $this->postJson('/api/ventas/' . Venta::query()->sole()->id . '/cancelar', ['motivo' => 'Error'])->assertOk();
        $this->getJson("/api/pedidos/{$id}")->assertJsonPath('status', 'listo')->assertJsonPath('venta_id', null);
        $this->assertEquals(10, $this->stock());
        $this->assertEquals(1500, $this->esperado()); // el dinero sigue siendo del pedido

        $this->entregar($id)->assertOk();
        $this->assertEquals([8, 1500], [$this->stock(), $this->esperado()]);
        $this->assertSame(1, Venta::query()->where('estado', 'completada')->count());
    }

    public function test_devolver_piezas_de_un_pedido_entregado(): void
    {
        $id = $this->pedir(['anticipo' => ['monto' => 500, 'metodo_pago' => 'tarjeta']]);
        $this->entregar($id)->assertOk();
        $venta = Venta::query()->with('items')->sole();
        $vela = $venta->items->firstWhere('producto_id', $this->vela->id);
        $this->postJson("/api/ventas/{$venta->id}/devolucion/previa", ['items' => [['id' => $vela->id, 'cantidad' => 1]]])->assertOk()->assertJsonPath('puede_tarjeta', true);
        $this->postJson("/api/ventas/{$venta->id}/devolucion", ['items' => [['id' => $vela->id, 'cantidad' => 1]], 'metodo' => 'efectivo'])->assertCreated();
        $this->assertEquals([9, 950], [$this->stock(), $this->esperado()]);
        $this->postJson("/api/ventas/{$venta->id}/devolucion", ['items' => [['id' => $vela->id, 'cantidad' => 1]], 'metodo' => 'tarjeta'])->assertCreated();
        $this->assertEquals([10, 950], [$this->stock(), $this->esperado()]);
    }

    public function test_descuentos_iva_fracciones_y_producto_borrado_cuadran(): void
    {
        $jamon = Producto::query()->create(['nombre' => 'Jamón', 'precio' => 180, 'precio_compra' => 90, 'stock' => 5, 'unidad' => 'kg']);
        $viejo = Producto::query()->create(['nombre' => 'Viejo', 'precio' => 10, 'precio_compra' => 5, 'stock' => 5]);
        $cliente = Cliente::query()->create(['nombre' => 'Eva']);
        $id = $this->pedir(['cliente_id' => $cliente->id, 'descuento' => 10, 'impuesto_pct' => 16, 'items' => [
            ['producto_id' => $jamon->id, 'descripcion' => 'Jamón (kg)', 'cantidad' => 1.255, 'precio_unitario' => 180, 'descuento' => 5],
            ['producto_id' => $viejo->id, 'descripcion' => 'Viejo', 'cantidad' => 3, 'precio_unitario' => 9.99],
            ['descripcion' => 'Mano de obra por hora', 'cantidad' => 1.5, 'precio_unitario' => 33.33],
        ]]);
        $viejo->delete();
        $total = (float) Pedido::find($id)->total;
        $this->entregar($id, ['pago' => ['monto' => $total, 'metodo_pago' => 'transferencia']])->assertOk();

        $venta = Venta::query()->with(['items' => fn ($q) => $q->orderBy('id')])->sole();
        $this->assertEquals($total, (float) $venta->total);
        $this->assertEqualsWithDelta((float) $venta->subtotal, (float) $venta->items->sum('subtotal'), 0.001);
        $this->assertEqualsWithDelta($total, (float) $venta->subtotal + (float) $venta->impuesto, 0.001);
        $this->assertEqualsWithDelta((float) $venta->subtotal * 0.16, (float) $venta->impuesto, 0.011);
        $this->assertSame(['Jamón', 'Viejo', 'Mano de obra por hora'], $venta->items->pluck('nombre_producto')->all());
        $this->assertEquals([1.255, 1.5], [$venta->items[0]->cantidad, $venta->items[2]->cantidad]);
        $this->assertEquals(3.745, (float) $jamon->fresh()->stock);
        $this->assertSame('transferencia', $venta->metodoPrincipal());
        $this->get('/t/pedido/' . Pedido::find($id)->ticket_token)->assertOk();
    }

    public function test_ya_cobrado_en_el_pos_y_apps_anteriores_no_registran_venta(): void
    {
        $id = $this->pedir();
        $this->entregar($id, ['sin_venta' => true])->assertOk()->assertJsonPath('status', 'entregado')->assertJsonPath('venta_id', null);
        $viejo = $this->pedir();
        $this->patchJson("/api/pedidos/{$viejo}/status", ['status' => 'entregado'])->assertOk();
        $this->assertSame(0, Venta::query()->count());

        // Con dinero en el pedido sí es una venta, también desde una app anterior.
        $con = $this->pedir(['anticipo' => ['monto' => 100, 'metodo_pago' => 'tarjeta']]);
        $this->entregar($con, ['sin_venta' => true])->assertStatus(422);
        $this->patchJson("/api/pedidos/{$con}/status", ['status' => 'entregado'])->assertStatus(422);
        $this->putJson("/api/pedidos/{$con}", ['status' => 'entregado'])->assertStatus(422);
        $this->postJson("/api/pedidos/{$con}/pagos", ['monto' => 400, 'metodo_pago' => 'tarjeta'])->assertCreated();
        $this->putJson("/api/pedidos/{$con}", ['status' => 'entregado'])->assertOk()->assertJsonPath('status', 'entregado');
        $this->assertSame(1, Venta::query()->count());
    }

    public function test_lista_por_fecha_de_entrega(): void
    {
        $dia = fn (int $n) => date('Y-m-d', strtotime(Fechas::hoy() . " {$n} days"));
        $ids = [];
        foreach (['sin' => null, 'hoy' => $dia(0), 'manana' => $dia(1), 'lejos' => $dia(9), 'tarde' => $dia(-2)] as $k => $f) {
            $ids[$k] = $this->pedir(['fecha_entrega' => $f]);
        }
        $this->patchJson("/api/pedidos/{$ids['manana']}/status", ['status' => 'listo'])->assertOk();
        $hecho = $this->pedir(['fecha_entrega' => $dia(0)]);
        $this->entregar($hecho, ['sin_venta' => true])->assertOk();

        $lista = fn (string $q) => $this->getJson("/api/pedidos?{$q}")->assertOk();
        $r = $lista('vista=por_entregar&per_page=3');
        $this->assertSame([$ids['tarde'], $ids['hoy'], $ids['manana']], $r->json('data.*.id'));
        $this->assertSame([2, ['por_entregar' => 5, 'hoy' => 1, 'manana' => 1, 'atrasados' => 1]], [$r->json('last_page'), $r->json('conteos')]);
        $this->assertSame([$ids['lejos'], $ids['sin']], $lista('vista=por_entregar&per_page=3&page=2')->json('data.*.id'));
        foreach (['hoy' => 'hoy', 'manana' => 'manana', 'atrasados' => 'tarde'] as $vista => $k) {
            $this->assertSame([$ids[$k]], $lista("vista={$vista}")->json('data.*.id'));
        }
        $this->assertSame($hecho, $lista('vista=todos')->json('data.0.id'));
        $this->assertCount(6, $lista('')->assertJsonMissingPath('conteos')->json('data'));
    }
}
