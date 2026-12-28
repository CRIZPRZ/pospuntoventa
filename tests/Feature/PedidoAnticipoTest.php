<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Cotizacion;
use App\Models\Empresa;
use App\Models\Pedido;
use App\Models\User;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Teléfono y anticipo de un pedido: el efectivo entra a la caja una sola vez y se puede devolver. */
class PedidoAnticipoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't', 'email' => 't@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addYear()]);
        app()->instance('tenant_id', $this->empresa->id);
        $this->ana = User::query()->create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        foreach (['ver pedidos', 'gestionar pedidos', 'ver cortes'] as $p) {
            $this->ana->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        Sanctum::actingAs($this->ana);
    }

    private function caja(): Caja
    {
        return Caja::query()->create(['user_id' => $this->ana->id, 'fondo_inicial' => 1000, 'total_efectivo' => 0, 'abierta_at' => now(), 'estado' => 'abierta']);
    }

    /** Pedido de $500. */
    private function pedir(array $extra = [])
    {
        return $this->postJson('/api/pedidos', $extra + [
            'nombre_cliente' => 'Luis', 'telefono_cliente' => '+525512345678', 'fecha' => Fechas::hoy(),
            'items' => [['descripcion' => 'Pastel', 'cantidad' => 2, 'precio_unitario' => 250]],
        ]);
    }

    private function pagar(int $id, float $monto, array $extra = [])
    {
        return $this->postJson("/api/pedidos/{$id}/pagos", $extra + ['monto' => $monto, 'metodo_pago' => 'efectivo']);
    }

    private function esperado(): float
    {
        return (float) $this->getJson('/api/caja/actual')->assertOk()->json('efectivo_esperado');
    }

    public function test_anticipo_en_efectivo_entra_a_la_caja_y_a_los_cortes(): void
    {
        $caja = $this->caja();
        $this->getJson('/api/pedidos/cajas')->assertOk()->assertJsonPath('data.0.id', $caja->id)->assertJsonPath('data.0.sugerida', true);
        $pedido = $this->pedir(['anticipo' => ['monto' => 200, 'metodo_pago' => 'efectivo', 'caja_id' => $caja->id]])
            ->assertCreated()->assertJsonPath('telefono_cliente', '+525512345678')->assertJsonPath('pagos.0.user.name', 'Ana');
        $this->assertEquals(200, $pedido->json('pagado'));
        $this->assertEquals(1200, $this->esperado());

        $this->pagar($pedido->json('id'), 300)->assertCreated(); // lo que resta, sin decir la caja: la suya
        $this->pagar($pedido->json('id'), 1)->assertStatus(422);
        $this->assertEquals(1500, $this->esperado());
        $this->assertEquals(500, $this->getJson('/api/pedidos?search=5512345678')->assertOk()->json('data.0.pagado'));
        $this->getJson('/api/pedidos?search=nadie')->assertOk()->assertJsonCount(0, 'data');

        $hoy = Fechas::hoy();
        $corte = $this->getJson('/api/cortes/hoy')->assertOk();
        $this->assertEquals([500, 1500, 500], [$corte->json('dinero_caja.pagos_clientes'), $corte->json('dinero_caja.total'), $corte->json('pagos_clientes')]);
        $periodo = $this->getJson("/api/cortes/periodo?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertOk();
        $this->assertEquals([500, 500], [$periodo->json('pagos_clientes'), $periodo->json('efectivo_neto')]);

        $this->postJson('/api/caja/cerrar', ['efectivo_contado' => 1500])->assertOk();
        $this->assertEquals(0, (float) $caja->fresh()->diferencia);
        $detalle = $this->getJson("/api/caja/cortes/{$caja->id}")->assertOk();
        $this->assertEquals([500, 0, 1500], [$detalle->json('anticipos_pedidos'), $detalle->json('abonos_clientes'), $detalle->json('esperado')]);
    }

    public function test_tarjeta_o_fuera_de_la_caja_no_suben_el_efectivo(): void
    {
        $this->caja();
        $id = $this->pedir(['anticipo' => ['monto' => 100, 'metodo_pago' => 'transferencia']])->assertCreated()->json('id');
        $this->pagar($id, 50, ['caja_id' => null])->assertCreated()->assertJsonPath('pagos.1.fuera_de_caja', true);
        $this->assertEquals(1000, $this->esperado());
        $corte = $this->getJson('/api/cortes/hoy')->assertOk();
        $this->assertEquals([0, 1000, 150], [$corte->json('dinero_caja.pagos_clientes'), $corte->json('dinero_caja.total'), $corte->json('pagos_clientes')]);
        $hoy = Fechas::hoy();
        $this->assertEquals(150, $this->getJson("/api/cortes/periodo?fecha_inicio={$hoy}&fecha_fin={$hoy}")->json('pagos_clientes_otros'));
    }

    public function test_devolver_el_anticipo_sale_de_la_caja(): void
    {
        $this->caja();
        $id = $this->pedir(['anticipo' => ['monto' => 200, 'metodo_pago' => 'efectivo']])->assertCreated()->json('id');
        $this->patchJson("/api/pedidos/{$id}/status", ['status' => 'cancelado'])->assertOk();
        $this->pagar($id, 50)->assertStatus(422); // cancelado: ya no recibe pagos
        $this->deleteJson("/api/pedidos/{$id}")->assertStatus(422);
        $this->pagar($id, 201, ['devolver' => true])->assertStatus(422);

        $this->assertEquals(0, $this->pagar($id, 200, ['devolver' => true])->assertCreated()->json('pagado'));
        $this->assertEquals(1000, $this->esperado());
        $this->assertEquals(1000, $this->getJson('/api/cortes/hoy')->json('dinero_caja.total'));
        $this->deleteJson("/api/pedidos/{$id}")->assertOk();
    }

    public function test_anticipo_invalido_no_deja_el_pedido_a_medias(): void
    {
        $cerrada = $this->caja();
        $cerrada->update(['estado' => 'cerrada']);
        $this->pedir(['anticipo' => ['monto' => 501, 'metodo_pago' => 'tarjeta']])->assertStatus(422);
        $this->pedir(['anticipo' => ['monto' => 100, 'metodo_pago' => 'efectivo', 'caja_id' => $cerrada->id]])->assertStatus(422);
        $this->assertSame(0, Pedido::query()->count());

        // Sin los campos nuevos (app de Windows anterior) sigue igual.
        $id = $this->pedir()->assertCreated()->assertJsonCount(0, 'pagos')->json('id');
        $this->pagar($id, 400, ['metodo_pago' => 'tarjeta'])->assertCreated();
        // El total no puede quedar abajo de lo pagado; el teléfono solo cambia si viene.
        $this->putJson("/api/pedidos/{$id}", ['items' => [['descripcion' => 'Pastel', 'cantidad' => 1, 'precio_unitario' => 250]]])->assertStatus(422);
        $this->assertEquals(500, (float) Pedido::find($id)->total);
        $this->putJson("/api/pedidos/{$id}", ['notas' => 'x'])->assertOk()->assertJsonPath('telefono_cliente', '+525512345678');
        $this->putJson("/api/pedidos/{$id}", ['telefono_cliente' => ''])->assertOk()->assertJsonPath('telefono_cliente', null);
        $this->get('/t/pedido/' . Pedido::find($id)->ticket_token)->assertOk();
        $this->assertSame(['Anticipo' => 400.0, 'Resta' => 100.0], Pedido::find($id)->renglonesPago());
    }

    public function test_pedido_de_cotizacion_conserva_el_telefono(): void
    {
        $this->ana->givePermissionTo(Permission::findOrCreate('gestionar cotizaciones', 'web'));
        $cliente = Cliente::query()->create(['nombre' => 'Eva', 'telefono' => '5599887766']);
        $cotizacion = Cotizacion::query()->create(['folio' => 'COT-1', 'cliente_id' => $cliente->id, 'nombre_cliente' => 'Eva', 'fecha' => Fechas::hoy(), 'subtotal' => 10, 'total' => 10]);
        $this->postJson("/api/cotizaciones/{$cotizacion->id}/convertir-pedido")->assertSuccessful();
        $this->assertSame('5599887766', Pedido::query()->first()->telefono_cliente);
    }
}
