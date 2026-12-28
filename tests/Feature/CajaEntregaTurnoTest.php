<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Empresa;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Entregar la caja al cambiar de turno: cierra con el conteo y abre la del que recibe. */
class CajaEntregaTurnoTest extends TestCase
{
    use RefreshDatabase;

    protected bool $cuentasCuadran = false; // pone saldos y existencias a mano

    private User $abi;
    private User $fati;
    private Sucursal $sucursal;

    protected function setUp(): void
    {
        parent::setUp();

        $empresa = Empresa::query()->create(['nombre' => 'Tienda', 'slug' => 'tienda-turno', 'email' => 'turno@example.test']);
        app()->instance('tenant_id', $empresa->id);
        $this->sucursal = Sucursal::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Centro', 'activo' => true]);
        $base = ['password' => 'secret123', 'empresa_id' => $empresa->id, 'sucursal_id' => $this->sucursal->id];
        $this->abi = User::query()->create(['name' => 'Abigail', 'email' => 'abi@example.test'] + $base);
        $this->fati = User::query()->create(['name' => 'Fátima', 'email' => 'fati@example.test'] + $base);
    }

    private function abrirComo(User $u, float $fondo): void
    {
        $this->actingAs($u, 'sanctum')->postJson('/api/caja/abrir', ['fondo_inicial' => $fondo])->assertCreated();
    }

    public function test_entrega_cierra_con_el_conteo_y_abre_la_caja_de_quien_recibe(): void
    {
        $this->abrirComo($this->abi, 1000);

        $this->getJson('/api/caja/receptores')->assertOk()
            ->assertJsonPath('data.0.name', 'Fátima')
            ->assertJsonPath('data.0.tiene_caja_abierta', false)
            ->assertJsonCount(1, 'data');

        $r = $this->postJson('/api/caja/entregar', ['efectivo_contado' => 1250, 'recibe_user_id' => $this->fati->id, 'conteo' => [['valor' => 50, 'cantidad' => 25]]])->assertOk();

        $cerrada = Caja::query()->find($r->json('cerrada.id'));
        $this->assertSame('cerrada', $cerrada->estado);
        $this->assertSame($this->fati->id, $cerrada->entregada_a);
        $this->assertEquals(1250, $cerrada->efectivo_contado);
        $this->assertEquals(250, $cerrada->diferencia); // esperaba 1000, contó 1250

        $nueva = Caja::query()->find($r->json('nueva.id'));
        $this->assertSame('abierta', $nueva->estado);
        $this->assertSame($this->fati->id, $nueva->user_id);
        $this->assertEquals(1250, $nueva->fondo_inicial);
        $this->assertSame($cerrada->id, $nueva->recibida_de_caja_id);

        // Fátima ya la ve como su caja abierta.
        $this->actingAs($this->fati, 'sanctum')->getJson('/api/caja/actual')->assertOk()->assertJsonPath('id', $nueva->id);
        $this->getJson('/api/caja/cortes')->assertOk();

        // El detalle del turno solo lo ve quien lo abrió (o el admin).
        $this->getJson("/api/caja/cortes/{$cerrada->id}")->assertNotFound();
        $this->actingAs($this->abi, 'sanctum')->getJson("/api/caja/cortes/{$cerrada->id}")->assertOk()
            ->assertJson(['esperado' => 1000, 'contado' => 1250, 'diferencia' => 250, 'entregada_a' => 'Fátima', 'piezas' => [['valor' => 50, 'cantidad' => 25]]]);
    }

    public function test_no_entrega_si_quien_recibe_ya_tiene_caja_abierta_y_no_cambia_nada(): void
    {
        $this->abrirComo($this->fati, 1000);
        $this->abrirComo($this->abi, 1000);

        $this->getJson('/api/caja/receptores')->assertJsonPath('data.0.tiene_caja_abierta', true);
        $this->postJson('/api/caja/entregar', ['efectivo_contado' => 900, 'recibe_user_id' => $this->fati->id])->assertStatus(422);

        $this->assertSame(2, Caja::query()->where('estado', 'abierta')->count());
    }

    public function test_rechaza_entregarse_a_si_mismo_o_a_otro_negocio(): void
    {
        $this->abrirComo($this->abi, 1000);
        $otra = Empresa::query()->create(['nombre' => 'Otra', 'slug' => 'otra-turno', 'email' => 'otra@example.test']);
        $ajeno = User::query()->create(['name' => 'Ajeno', 'email' => 'ajeno@example.test', 'password' => 'secret123', 'empresa_id' => $otra->id]);

        $this->postJson('/api/caja/entregar', ['efectivo_contado' => 1000, 'recibe_user_id' => $this->abi->id])->assertStatus(422);
        $this->postJson('/api/caja/entregar', ['efectivo_contado' => 1000, 'recibe_user_id' => $ajeno->id])->assertStatus(422);
        $this->postJson('/api/caja/entregar', ['efectivo_contado' => 1000])->assertStatus(422);
        $this->assertSame(1, Caja::query()->where('estado', 'abierta')->count());
    }

    public function test_en_caja_compartida_la_entrega_deja_una_sola_caja_abierta(): void
    {
        $this->sucursal->update(['modo_caja' => 'compartida']);
        $this->abrirComo($this->abi, 1000);

        $this->postJson('/api/caja/entregar', ['efectivo_contado' => 1000, 'recibe_user_id' => $this->fati->id])->assertOk();

        $abiertas = Caja::query()->where('estado', 'abierta')->get();
        $this->assertCount(1, $abiertas);
        $this->assertSame($this->fati->id, $abiertas->first()->user_id);
    }

    public function test_corte_del_dia_no_suma_dos_veces_las_ventas_del_turno_entregado(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-23 12:00', \App\Support\Fechas::tz()));
        $permiso = \Spatie\Permission\Models\Permission::findOrCreate('ver cortes', 'web');
        $this->fati->givePermissionTo($permiso);
        $vender = function (User $u, float $monto) {
            $venta = \App\Models\Venta::query()->create(['sucursal_id' => $this->sucursal->id, 'user_id' => $u->id, 'folio' => "V-{$u->id}",
                'subtotal' => $monto, 'total' => $monto, 'tipo_pago' => 'efectivo', 'estado' => 'completada']);
            $venta->pagos()->create(['metodo' => 'efectivo', 'monto' => $monto]);
            Caja::query()->where('user_id', $u->id)->where('estado', 'abierta')->increment('total_efectivo', $monto);
        };

        $this->abrirComo($this->abi, 1000);
        $vender($this->abi, 500);
        $this->travel(1)->hours();
        $this->postJson('/api/caja/entregar', ['efectivo_contado' => 1500, 'recibe_user_id' => $this->fati->id])->assertOk();
        $vender($this->fati, 200);

        $this->actingAs($this->fati, 'sanctum');
        $corte = $this->getJson('/api/cortes/hoy')->assertOk();
        $this->assertEquals([1000, 1700], [$corte->json('entradas_efectivo.inicio_caja'), $corte->json('dinero_caja.total')]);
        $this->assertEquals(1700, $this->getJson('/api/caja/actual')->json('efectivo_esperado'));

        // Solo de quien recibió: sí empezó con lo que le entregaron.
        $suyo = $this->getJson("/api/cortes/hoy?cajero_id={$this->fati->id}")->assertOk();
        $this->assertEquals([1500, 1700], [$suyo->json('entradas_efectivo.inicio_caja'), $suyo->json('dinero_caja.total')]);
    }
}
