<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Empresa;
use App\Models\MovimientoCaja;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CajaChicaGrandeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $cajero;
    private Sucursal $sucursal;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->admin, $this->cajero, $this->sucursal] = $this->negocio('uno');
    }

    private function negocio(string $slug): array
    {
        $empresa = Empresa::query()->create(['nombre' => $slug, 'slug' => $slug, 'email' => "$slug@example.test", 'plan_estado' => 'activo', 'plan_vigente_hasta' => now()->addYear()]);
        $sucursal = Sucursal::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Centro', 'activo' => true]);
        $usuarios = [];
        foreach (['admin', 'cajero'] as $rol) {
            $user = User::query()->create(['name' => $rol, 'email' => "$rol-$slug@example.test", 'password' => 'secret123', 'empresa_id' => $empresa->id, 'sucursal_id' => $sucursal->id]);
            $role = Role::find(DB::table('roles')->insertGetId(['name' => $rol, 'guard_name' => 'web', 'empresa_id' => $empresa->id, 'created_at' => now(), 'updated_at' => now()]));
            $role->givePermissionTo(Permission::firstOrCreate(['name' => 'gestionar caja', 'guard_name' => 'web']));
            $user->assignRole($role);
            $usuarios[] = $user;
        }

        return [...$usuarios, $sucursal];
    }

    private function como(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    /** @return array{0:int,1:int} ids de chica y grande */
    private function activar(float $chica = 500, float $grande = 0): array
    {
        $r = $this->como($this->admin)->postJson('/api/caja/fondos/activar', ['activo' => true, 'fondos' => [
            ['nombre' => 'Caja chica', 'saldo_inicial' => $chica],
            ['nombre' => 'Caja grande', 'saldo_inicial' => $grande, 'solo_admin' => true],
        ]])->assertOk();

        return array_column($r->json('fondos'), 'id');
    }

    private function turno(User $user, float $fondo = 1000, float $ventas = 3000): Caja
    {
        return Caja::query()->create([
            'empresa_id' => $user->empresa_id, 'sucursal_id' => $this->sucursal->id, 'user_id' => $user->id,
            'fondo_inicial' => $fondo, 'total_efectivo' => $ventas, 'abierta_at' => now(), 'estado' => 'abierta',
        ]);
    }

    private function mover(string $tipo, $origen, $destino, float $monto, ?string $motivo = 'x')
    {
        return $this->postJson('/api/caja/movimientos', compact('tipo', 'origen', 'destino', 'monto', 'motivo'));
    }

    private function saldo(int $id): float
    {
        return (float) collect($this->como($this->admin)->getJson('/api/caja/fondos')->json('fondos'))->firstWhere('id', $id)['saldo'];
    }

    public function test_apagado_por_defecto(): void
    {
        $this->como($this->admin)->getJson('/api/caja/fondos')->assertOk()->assertJson(['activo' => false, 'fondos' => []]);
        $this->mover('entrada', null, 'ventas', 10)->assertStatus(422);
    }

    public function test_ejemplo_de_un_dia_y_cierre_cuadrado(): void
    {
        [$chica, $grande] = $this->activar();
        $this->turno($this->cajero);

        $this->como($this->cajero);
        $this->mover('traspaso', 'ventas', $grande, 2500)->assertCreated();
        $this->mover('gasto', $chica, null, 200, 'Bolsas')->assertCreated();
        $this->getJson('/api/caja/actual')->assertOk()->assertJson(['efectivo_esperado' => 1500, 'salidas_movimientos' => 2500]);

        $corte = $this->como($this->admin)->getJson('/api/cortes/hoy?fecha=' . \App\Support\Fechas::hoy())->assertOk();
        $this->assertEquals(2500, $corte->json('dinero_caja.salidas_caja'));
        $this->assertEquals(300, $this->saldo($chica));
        $this->assertEquals(2500, $this->saldo($grande));

        $r = $this->como($this->cajero)->postJson('/api/caja/cerrar', ['efectivo_contado' => 1500])->assertOk();
        $this->assertEquals(0, $r->json('diferencia'));

        // Cerrada: sus movimientos quedan fijos.
        $mov = MovimientoCaja::query()->where('tipo', 'traspaso')->first();
        $this->como($this->admin)->postJson("/api/caja/movimientos/{$mov->id}/cancelar")->assertStatus(422);
    }

    public function test_no_se_saca_mas_de_lo_que_hay(): void
    {
        [$chica, $grande] = $this->activar(500);
        $this->turno($this->admin, 100, 0);
        $this->mover('gasto', $chica, null, 500.01)->assertStatus(422);
        $this->mover('traspaso', 'ventas', $grande, 101)->assertStatus(422);
        $this->mover('traspaso', $chica, $chica, 1)->assertStatus(422);
        $this->mover('gasto', $chica, null, 10, null)->assertStatus(422);
        $this->assertEquals(500, $this->saldo($chica));
    }

    public function test_cancelar_regresa_el_dinero_una_sola_vez_y_no_deja_en_negativo(): void
    {
        [$chica, $grande] = $this->activar(500);
        $id = $this->mover('traspaso', $chica, $grande, 300)->json('id');
        $this->mover('gasto', $grande, null, 100)->assertCreated();
        $this->postJson("/api/caja/movimientos/$id/cancelar")->assertStatus(422);

        $gasto = MovimientoCaja::query()->where('tipo', 'gasto')->value('id');
        $this->postJson("/api/caja/movimientos/$gasto/cancelar")->assertOk();
        $this->postJson("/api/caja/movimientos/$gasto/cancelar")->assertStatus(422);
        $this->postJson("/api/caja/movimientos/$id/cancelar")->assertOk();
        $this->assertEquals(500, $this->saldo($chica));
        $this->assertEquals(0, $this->saldo($grande));
    }

    public function test_cajero_no_ve_ni_saca_de_la_grande_ni_configura(): void
    {
        [$chica, $grande] = $this->activar(500, 9000);
        $this->como($this->cajero);
        $fondos = collect($this->getJson('/api/caja/fondos')->json('fondos'))->keyBy('id');
        $this->assertNull($fondos[$grande]['saldo']);
        $this->assertEquals(500, $fondos[$chica]['saldo']);
        $this->mover('gasto', $grande, null, 10)->assertStatus(403);
        $this->mover('traspaso', $grande, $chica, 10)->assertStatus(403);
        $this->assertCount(1, $this->getJson('/api/caja/movimientos')->json('data')); // solo el inicial de la chica
        $this->postJson('/api/caja/fondos', ['nombre' => 'Banco'])->assertStatus(403);
        $this->putJson("/api/caja/fondos/$grande", ['solo_admin' => false])->assertStatus(403);
        $this->postJson('/api/caja/fondos/activar', ['activo' => false])->assertStatus(403);
        $this->postJson('/api/caja/movimientos/1/cancelar')->assertStatus(403);
    }

    public function test_desactivar_exige_saldo_cero_y_nombre_no_se_repite(): void
    {
        [$chica, $grande] = $this->activar(500);
        $this->putJson("/api/caja/fondos/$chica", ['activo' => false])->assertStatus(422);
        $this->putJson("/api/caja/fondos/$grande", ['activo' => false])->assertOk();
        $this->mover('traspaso', $chica, $grande, 10)->assertStatus(422);
        $this->postJson('/api/caja/fondos', ['nombre' => 'Caja chica'])->assertStatus(422);
        $this->postJson('/api/caja/fondos', ['nombre' => 'Banco', 'saldo_inicial' => 50])->assertCreated();

        // Apagar y prender no duplica ni pierde nada.
        $this->postJson('/api/caja/fondos/activar', ['activo' => false])->assertOk();
        $this->activar(999);
        $this->assertEquals(500, $this->saldo($chica));
    }

    public function test_la_caja_de_ventas_puede_ser_la_chica(): void
    {
        $r = $this->como($this->admin)->postJson('/api/caja/fondos/activar', ['activo' => true, 'nombre_ventas' => 'Caja chica', 'fondos' => [
            ['nombre' => 'Caja grande', 'solo_admin' => true],
        ]])->assertOk()->assertJson(['nombre_ventas' => 'Caja chica'])->assertJsonCount(1, 'fondos');
        $grande = $r->json('fondos.0.id');
        $this->turno($this->admin);

        $this->mover('traspaso', 'ventas', $grande, 2500)->assertCreated();
        $this->mover('gasto', 'ventas', null, 200, 'Bolsas')->assertCreated();
        $this->getJson('/api/caja/movimientos')->assertJsonFragment(['origen' => 'Caja chica', 'destino' => 'Caja grande']);
        $this->getJson('/api/caja/actual')->assertJson(['efectivo_esperado' => 1300]);
        $this->assertStringContainsString('Caja chica hay $1,300.00', $this->mover('gasto', 'ventas', null, 1301)->assertStatus(422)->json('message'));

        // No puede haber dos "Caja chica", y el nombre rechazado no se guarda.
        $this->postJson('/api/caja/fondos', ['nombre' => 'caja chica'])->assertStatus(422);
        $this->postJson('/api/caja/fondos/activar', ['activo' => true, 'nombre_ventas' => 'Caja grande'])->assertStatus(422);
        $this->getJson('/api/caja/fondos')->assertJson(['nombre_ventas' => 'Caja chica'])->assertJsonCount(1, 'fondos');
    }

    public function test_otro_negocio_no_puede_usar_mis_cajas(): void
    {
        [$chica] = $this->activar(500);
        $mov = MovimientoCaja::query()->value('id');
        [$otro] = $this->negocio('dos');
        $this->como($otro)->postJson('/api/caja/fondos/activar', ['activo' => true])->assertOk()->assertJson(['fondos' => []]);
        $this->mover('gasto', $chica, null, 10)->assertStatus(422);
        $this->putJson("/api/caja/fondos/$chica", ['nombre' => 'X'])->assertNotFound();
        $this->postJson("/api/caja/movimientos/$mov/cancelar")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/caja/movimientos')->json('data'));
    }
}
