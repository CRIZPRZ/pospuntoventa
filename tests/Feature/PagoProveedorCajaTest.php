<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Empresa;
use App\Models\PagoProveedor;
use App\Models\User;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Un pago a proveedor en efectivo sale de la caja: baja lo que debe haber y se resta una sola vez en el corte. */
class PagoProveedorCajaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't', 'email' => 't@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addYear()]);
        app()->instance('tenant_id', $this->empresa->id);
        $this->ana = $this->usuario('Ana');
        foreach (['ver pagos proveedores', 'gestionar pagos proveedores', 'ver cortes'] as $p) {
            $this->ana->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        Sanctum::actingAs($this->ana);
    }

    private function usuario(string $nombre): User
    {
        return User::query()->create(['name' => $nombre, 'email' => "{$nombre}@example.test", 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
    }

    private function caja(User $user, float $fondo = 1000): Caja
    {
        return Caja::query()->create(['user_id' => $user->id, 'fondo_inicial' => $fondo, 'total_efectivo' => 0, 'abierta_at' => now(), 'estado' => 'abierta']);
    }

    private function datos(array $extra = []): array
    {
        return $extra + ['concepto' => 'Jabón', 'monto' => 30, 'metodo_pago' => 'efectivo', 'fecha' => Fechas::hoy()];
    }

    private function pagar(array $extra = [])
    {
        return $this->postJson('/api/pagos-proveedores', $this->datos($extra));
    }

    private function editar(array $extra)
    {
        return $this->putJson('/api/pagos-proveedores/' . PagoProveedor::query()->latest('id')->value('id'), $this->datos($extra));
    }

    private function esperado(): float
    {
        return (float) $this->getJson('/api/caja/actual')->assertOk()->json('efectivo_esperado');
    }

    public function test_efectivo_baja_lo_que_debe_haber_y_la_caja_cuadra(): void
    {
        $caja = $this->caja($this->ana);
        $this->pagar()->assertCreated()->assertJsonPath('data.caja_id', $caja->id);
        $this->assertEquals(970, $this->esperado());

        $corte = $this->getJson('/api/cortes/hoy')->assertOk();
        $this->assertEquals([30, 970], [$corte->json('dinero_caja.pago_proveedores'), $corte->json('dinero_caja.total')]);

        $this->postJson('/api/caja/cerrar', ['efectivo_contado' => 970])->assertOk();
        $this->assertEquals(0, (float) $caja->fresh()->diferencia);
        $detalle = $this->getJson("/api/caja/cortes/{$caja->id}")->assertOk();
        $this->assertEquals([30, 970, 0], [$detalle->json('pagos_proveedores'), $detalle->json('esperado'), $detalle->json('cambios_despues')]);

        // Corregirlo después no reescribe el cierre: se ve como cambio posterior.
        $this->editar(['monto' => 50, 'caja_id' => $caja->id])->assertOk();
        $this->assertEquals(20, $this->getJson("/api/caja/cortes/{$caja->id}")->json('cambios_despues'));
    }

    public function test_tarjeta_transferencia_o_fuera_de_la_caja_no_bajan_el_efectivo(): void
    {
        $this->caja($this->ana);
        $this->pagar(['metodo_pago' => 'transferencia'])->assertCreated()->assertJsonPath('data.caja_id', null);
        $this->pagar(['caja_id' => null, 'monto' => 40])->assertCreated()->assertJsonPath('data.fuera_de_caja', true);
        $this->assertEquals(1000, $this->esperado());

        $corte = $this->getJson('/api/cortes/hoy');
        $this->assertEquals([0, 1000, 70], [$corte->json('dinero_caja.pago_proveedores'), $corte->json('dinero_caja.total'), $corte->json('pagos_proveedores')]);
        $hoy = Fechas::hoy();
        $periodo = $this->getJson("/api/cortes/periodo?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertOk();
        $this->assertEquals([0, 70, 0], [$periodo->json('pagos_proveedores'), $periodo->json('pagos_proveedores_otros'), $periodo->json('efectivo_neto')]);
    }

    public function test_editar_liga_cambia_y_quita_de_la_caja(): void
    {
        PagoProveedor::query()->create(['concepto' => 'Jabón', 'monto' => 30, 'metodo_pago' => 'efectivo', 'user_id' => $this->ana->id]);
        $caja = $this->caja($this->ana, 100);
        $this->editar(['caja_id' => $caja->id])->assertOk();
        $this->assertEquals(70, $this->esperado());
        $this->editar(['caja_id' => $caja->id, 'monto' => 100])->assertOk(); // lo suyo no cuenta dos veces
        $this->assertEquals(0, $this->esperado());
        $this->editar(['caja_id' => $caja->id, 'monto' => 101])->assertStatus(422);
        $this->editar(['metodo_pago' => 'tarjeta', 'caja_id' => $caja->id])->assertOk()->assertJsonPath('data.fuera_de_caja', false);
        $this->assertEquals(100, $this->esperado());
    }

    public function test_que_caja_se_elige_sola(): void
    {
        $this->pagar()->assertCreated()->assertJsonPath('data.caja_id', null); // sin cajas abiertas
        $belen = $this->caja($this->usuario('Belen'));
        $this->pagar()->assertJsonPath('data.caja_id', $belen->id);
        $this->getJson('/api/pagos-proveedores')->assertJsonPath('cajas.0.nombre', 'Belen')->assertJsonPath('cajas.0.sugerida', true);
        $this->caja($this->usuario('Caro'));
        $this->pagar()->assertJsonPath('data.caja_id', null); // dos abiertas y ninguna suya: no adivina
        $mia = $this->caja($this->ana, 10);
        $this->pagar(['monto' => 5])->assertJsonPath('data.caja_id', $mia->id);
        $this->pagar()->assertCreated()->assertJsonPath('data.caja_id', null); // no alcanza y nadie la eligió
        $this->pagar(['caja_id' => $mia->id])->assertStatus(422);
    }

    public function test_pago_de_otro_dia_o_caja_cerrada_o_ajena(): void
    {
        $caja = $this->caja($this->ana);
        $this->pagar(['fecha' => now(Fechas::tz())->subDay()->toDateString()])->assertCreated()->assertJsonPath('data.caja_id', null);
        $caja->update(['estado' => 'cerrada']);
        $this->pagar(['caja_id' => $caja->id])->assertStatus(422);

        $otra = Empresa::query()->create(['nombre' => 'O', 'slug' => 'o', 'email' => 'o@example.test']);
        $ajena = Caja::query()->create(['empresa_id' => $otra->id, 'user_id' => $this->ana->id, 'fondo_inicial' => 500, 'abierta_at' => now(), 'estado' => 'abierta']);
        $this->pagar(['caja_id' => $ajena->id])->assertStatus(422);
    }
}
