<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\PagoProveedor;
use App\Models\User;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Pagos a proveedores con fecha y hora elegidas (registrar pagos de otros días). */
class PagoProveedorFechaTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $empresa = Empresa::query()->create(['nombre' => 'Tienda', 'slug' => 'tienda-pagos', 'email' => 'pagos@example.test']);
        app()->instance('tenant_id', $empresa->id);
        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana-pagos@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        foreach (['ver pagos proveedores', 'gestionar pagos proveedores'] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $this->user->givePermissionTo(['ver pagos proveedores', 'gestionar pagos proveedores']);
    }

    private function pago(array $extra = [])
    {
        return $this->actingAs($this->user, 'sanctum')->postJson('/api/pagos-proveedores',
            ['concepto' => 'Compras', 'monto' => 15, 'metodo_pago' => 'efectivo'] + $extra);
    }

    public function test_guarda_la_fecha_y_hora_elegidas_en_hora_del_negocio(): void
    {
        $ayer = now(Fechas::tz())->subDay()->toDateString();
        $this->pago(['fecha' => "{$ayer}T09:30"])->assertCreated();

        $pago = PagoProveedor::query()->first();
        $this->assertSame("{$ayer} 09:30", Carbon::parse($pago->created_at)->tz(Fechas::tz())->format('Y-m-d H:i'));

        // Sale en el filtro de ese día, no en el de hoy.
        $this->getJson("/api/pagos-proveedores?fecha={$ayer}")->assertJsonCount(1, 'data');
        $this->getJson('/api/pagos-proveedores?fecha=' . Fechas::hoy())->assertJsonCount(0, 'data');
    }

    public function test_sin_fecha_usa_ahora_y_editar_puede_cambiarla(): void
    {
        $this->pago()->assertCreated();
        $pago = PagoProveedor::query()->first();
        $this->assertTrue(Carbon::parse($pago->created_at)->gt(now()->subMinute()));

        $dia = now(Fechas::tz())->subDays(3)->toDateString();
        $this->putJson("/api/pagos-proveedores/{$pago->id}", ['concepto' => 'Compras', 'monto' => 20, 'metodo_pago' => 'efectivo', 'fecha' => "{$dia}T18:05"])->assertOk();
        $this->assertSame("{$dia} 18:05", Carbon::parse($pago->fresh()->created_at)->tz(Fechas::tz())->format('Y-m-d H:i'));
    }

    public function test_solo_dia_queda_a_mediodia_y_editar_sin_cambiar_dia_conserva_la_hora(): void
    {
        $ayer = now(Fechas::tz())->subDay()->toDateString();
        $this->pago(['fecha' => $ayer])->assertCreated();
        $pago = PagoProveedor::query()->first();
        $this->assertSame("{$ayer} 12:00", Carbon::parse($pago->created_at)->tz(Fechas::tz())->format('Y-m-d H:i'));

        $this->pago(['fecha' => Fechas::hoy()])->assertCreated();
        $this->assertTrue(Carbon::parse(PagoProveedor::query()->latest('id')->first()->created_at)->gt(now()->subMinute()));

        $this->pago(['fecha' => "{$ayer}T07:15"])->assertCreated();
        $conHora = PagoProveedor::query()->latest('id')->first();
        $this->putJson("/api/pagos-proveedores/{$conHora->id}", ['concepto' => 'Otro', 'monto' => 5, 'metodo_pago' => 'efectivo', 'fecha' => $ayer])->assertOk();
        $this->assertSame("{$ayer} 07:15", Carbon::parse($conHora->fresh()->created_at)->tz(Fechas::tz())->format('Y-m-d H:i'));
    }

    public function test_rechaza_fecha_futura_o_muy_vieja(): void
    {
        $this->pago(['fecha' => now(Fechas::tz())->addDay()->format('Y-m-d\TH:i')])->assertStatus(422)->assertJsonValidationErrors('fecha');
        $this->pago(['fecha' => now(Fechas::tz())->subYears(2)->format('Y-m-d\TH:i')])->assertStatus(422);
        $this->assertSame(0, PagoProveedor::query()->count());
    }
}
