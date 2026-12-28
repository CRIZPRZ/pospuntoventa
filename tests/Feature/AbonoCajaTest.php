<?php

namespace Tests\Feature;

use App\Models\Abono;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\User;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Un abono en efectivo entra a la caja: sube lo que debe haber y se suma una sola vez en el corte. */
class AbonoCajaTest extends TestCase
{
    use RefreshDatabase;

    protected bool $cuentasCuadran = false; // pone saldos y existencias a mano

    private Empresa $empresa;
    private User $ana;
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't', 'email' => 't@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addYear()]);
        app()->instance('tenant_id', $this->empresa->id);
        $this->ana = $this->usuario('Ana');
        foreach (['ver abonos', 'gestionar abonos', 'ver cortes'] as $p) {
            $this->ana->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        $this->cliente = Cliente::query()->create(['nombre' => 'Luis', 'saldo_credito' => 1000, 'limite_credito' => 2000]);
        Sanctum::actingAs($this->ana);
    }

    private function usuario(string $nombre): User
    {
        return User::query()->create(['name' => $nombre, 'email' => "{$nombre}@example.test", 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
    }

    private function caja(User $user): Caja
    {
        return Caja::query()->create(['user_id' => $user->id, 'fondo_inicial' => 1000, 'total_efectivo' => 0, 'abierta_at' => now(), 'estado' => 'abierta']);
    }

    private function abonar(array $extra = [])
    {
        return $this->postJson('/api/abonos', $extra + ['cliente_id' => $this->cliente->id, 'monto' => 200, 'metodo_pago' => 'efectivo']);
    }

    private function esperado(): float
    {
        return (float) $this->getJson('/api/caja/actual')->assertOk()->json('efectivo_esperado');
    }

    public function test_efectivo_sube_lo_que_debe_haber_y_la_caja_cuadra(): void
    {
        $caja = $this->caja($this->ana);
        $this->abonar()->assertCreated()->assertJsonPath('caja_id', $caja->id)->assertJsonPath('user_id', $this->ana->id);
        $this->assertEquals(1200, $this->esperado());
        $this->assertEquals(800, (float) $this->cliente->fresh()->saldo_credito);

        $corte = $this->getJson('/api/cortes/hoy')->assertOk();
        $this->assertEquals([200, 1200], [$corte->json('dinero_caja.pagos_clientes'), $corte->json('dinero_caja.total')]);

        $this->postJson('/api/caja/cerrar', ['efectivo_contado' => 1200])->assertOk();
        $this->assertEquals(0, (float) $caja->fresh()->diferencia);
        $detalle = $this->getJson("/api/caja/cortes/{$caja->id}")->assertOk();
        $this->assertEquals([200, 1200, 0], [$detalle->json('abonos_clientes'), $detalle->json('esperado'), $detalle->json('cambios_despues')]);
    }

    public function test_tarjeta_transferencia_o_fuera_de_la_caja_no_suben_el_efectivo(): void
    {
        $caja = $this->caja($this->ana);
        $this->abonar(['metodo_pago' => 'tarjeta', 'caja_id' => $caja->id])->assertCreated()->assertJsonPath('caja_id', null)->assertJsonPath('fuera_de_caja', false);
        $this->abonar(['metodo_pago' => 'transferencia'])->assertCreated();
        $this->abonar(['caja_id' => null, 'monto' => 50])->assertCreated()->assertJsonPath('fuera_de_caja', true);
        $this->assertEquals(1000, $this->esperado());

        $corte = $this->getJson('/api/cortes/hoy')->assertOk();
        $this->assertEquals([0, 1000, 450], [$corte->json('dinero_caja.pagos_clientes'), $corte->json('dinero_caja.total'), $corte->json('pagos_clientes')]);
        $hoy = Fechas::hoy();
        $periodo = $this->getJson("/api/cortes/periodo?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertOk();
        $this->assertEquals([0, 450, 0], [$periodo->json('pagos_clientes'), $periodo->json('pagos_clientes_otros'), $periodo->json('efectivo_neto')]);
    }

    public function test_que_caja_se_elige_sola(): void
    {
        $this->abonar(['monto' => 10])->assertCreated()->assertJsonPath('caja_id', null)->assertJsonPath('fuera_de_caja', false); // sin cajas abiertas
        $belen = $this->caja($this->usuario('Belen'));
        $this->getJson('/api/abonos/cajas')->assertOk()->assertJsonPath('data.0.nombre', 'Belen')->assertJsonPath('data.0.sugerida', true);
        $this->abonar(['monto' => 10])->assertJsonPath('caja_id', $belen->id);
        $this->caja($this->usuario('Caro'));
        $this->abonar(['monto' => 10])->assertJsonPath('caja_id', null); // dos abiertas y ninguna suya: no adivina
        $mia = $this->caja($this->ana);
        $this->abonar(['monto' => 10])->assertJsonPath('caja_id', $mia->id);
        $this->getJson('/api/abonos')->assertOk()->assertJsonCount(4)->assertJsonFragment(['name' => 'Ana']);
    }

    public function test_caja_cerrada_o_ajena_se_rechaza_sin_tocar_la_deuda(): void
    {
        $cerrada = $this->caja($this->ana);
        $cerrada->update(['estado' => 'cerrada']);
        $otra = Empresa::query()->create(['nombre' => 'O', 'slug' => 'o', 'email' => 'o@example.test']);
        $ajena = Caja::query()->create(['empresa_id' => $otra->id, 'user_id' => $this->ana->id, 'fondo_inicial' => 500, 'abierta_at' => now(), 'estado' => 'abierta']);
        foreach ([$cerrada, $ajena] as $caja) {
            $this->abonar(['caja_id' => $caja->id])->assertStatus(422);
        }
        $this->assertSame(0, Abono::query()->count());
        $this->assertEquals(1000, (float) $this->cliente->fresh()->saldo_credito);
    }
}
