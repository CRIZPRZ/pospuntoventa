<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\CorteCompartido;
use App\Models\Empresa;
use App\Models\Sucursal;
use App\Models\User;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Enlace público de un corte: se ve sin sesión, es una copia y vence. */
class CorteCompartidoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.frontend_url' => 'https://pos.test']);
        $empresa = Empresa::query()->create(['nombre' => 'Blushing', 'slug' => 'bl', 'email' => 'bl@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
        $sucursal = Sucursal::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Centro', 'activo' => true]);
        $this->user = User::query()->create(['name' => 'Abi', 'email' => 'abi-c@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id, 'sucursal_id' => $sucursal->id]);
        Caja::query()->create(['empresa_id' => $empresa->id, 'sucursal_id' => $sucursal->id, 'user_id' => $this->user->id, 'fondo_inicial' => 400, 'estado' => 'abierta', 'abierta_at' => now()]);
    }

    private function entrar(): void
    {
        $this->user->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']));
        Sanctum::actingAs($this->user);
    }

    private function vender(float $precio): void
    {
        $this->postJson('/api/ventas', ['tipo_pago' => 'efectivo', 'items' => [['nombre' => 'Arreglo', 'precio_unitario' => $precio, 'cantidad' => 1]]])->assertCreated();
    }

    private function sinSesion(): void
    {
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('tenant_id');
        app()->forgetInstance('sucursal_id');
    }

    public function test_se_ve_sin_sesion_y_no_cambia_con_ventas_posteriores(): void
    {
        $this->entrar();
        $this->vender(100);
        $url = $this->postJson('/api/cortes/compartir', ['tipo' => 'dia', 'fecha' => Fechas::hoy()])->assertCreated()->json('url');
        $this->vender(50);
        $this->assertStringStartsWith('https://pos.test/corte/', $url);

        $this->sinSesion();
        $this->getJson('/api/cortes-compartidos/' . basename($url))->assertOk()
            ->assertJsonPath('negocio', 'Blushing')->assertJsonPath('sucursal', 'Centro')->assertJsonPath('tipo', 'dia')
            ->assertJsonPath('corte.ventas_totales', 100)->assertJsonPath('corte.dinero_caja.total', 500);
        $this->getJson('/api/cortes/hoy')->assertStatus(401);
    }

    public function test_periodo(): void
    {
        $this->entrar();
        $this->vender(100);
        $url = $this->postJson('/api/cortes/compartir', ['tipo' => 'periodo', 'fecha_inicio' => Fechas::hoy(), 'fecha_fin' => Fechas::hoy()])->assertCreated()->json('url');
        $this->sinSesion();
        $this->getJson('/api/cortes-compartidos/' . basename($url))->assertOk()->assertJsonPath('corte.ventas_totales', 100)->assertJsonCount(1, 'corte.por_dia')->assertJsonPath('corte.cajero', 'TODOS');
    }

    public function test_pdf_de_dia_y_de_periodo_sin_sesion(): void
    {
        $this->entrar();
        $this->vender(100);
        $dia = $this->postJson('/api/cortes/compartir', ['tipo' => 'dia', 'fecha' => Fechas::hoy()])->json('token');
        $periodo = $this->postJson('/api/cortes/compartir', ['tipo' => 'periodo', 'fecha_inicio' => Fechas::hoy(), 'fecha_fin' => Fechas::hoy()])->json('token');
        $this->sinSesion();
        foreach ([$dia, $periodo] as $token) {
            $res = $this->get("/api/cortes-compartidos/{$token}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $res->getContent());
        }
        $this->get('/api/cortes-compartidos/otro/pdf')->assertNotFound();
    }

    public function test_vencido_o_inexistente_no_se_ve(): void
    {
        $this->entrar();
        $url = $this->postJson('/api/cortes/compartir', ['tipo' => 'dia', 'fecha' => Fechas::hoy()])->json('url');
        CorteCompartido::query()->update(['expira_at' => now()->subMinute()]);
        $this->getJson('/api/cortes-compartidos/' . basename($url))->assertNotFound();
        $this->getJson('/api/cortes-compartidos/otro')->assertNotFound();
    }

    public function test_compartir_exige_permiso(): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson('/api/cortes/compartir', ['tipo' => 'dia', 'fecha' => Fechas::hoy()])->assertStatus(403);
        $this->assertSame(0, CorteCompartido::count());
    }
}
