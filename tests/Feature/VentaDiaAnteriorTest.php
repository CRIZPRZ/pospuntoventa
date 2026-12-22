<?php

namespace Tests\Feature;

use App\Events\VentaCompletada;
use App\Http\Controllers\Api\CortesController;
use App\Http\Controllers\Api\VentaController;
use App\Models\Caja;
use App\Models\Empresa;
use App\Models\InventarioMovimiento;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Support\Fechas;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Ventas de la libreta: se capturan hoy pero cuentan en el día en que se hicieron. */
class VentaDiaAnteriorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([VentaCompletada::class]);
        Carbon::setTestNow(Carbon::parse('2026-12-21 03:00:00', 'UTC')); // 9 pm del 20 en México

        $empresa = Empresa::query()->create(['nombre' => 'Local', 'slug' => 'local', 'email' => 'local@example.test']);
        app()->instance('tenant_id', $empresa->id);
        $this->admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        $roleId = DB::table('roles')->insertGetId(['name' => 'admin', 'guard_name' => 'web', 'empresa_id' => $empresa->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->admin->assignRole(Role::find($roleId));

        $this->producto = Producto::query()->create([
            'empresa_id' => $empresa->id, 'nombre' => 'Blusa', 'precio' => 100, 'precio_compra' => 50, 'stock' => 5, 'control_stock' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function vender(array $extra, int $cantidad = 2, ?User $user = null)
    {
        $request = Request::create('/api/ventas', 'POST', $extra + [
            'tipo_pago' => 'efectivo',
            'items'     => [['producto_id' => $this->producto->id, 'cantidad' => $cantidad, 'precio_unitario' => 90]],
        ]);
        $request->setUserResolver(fn () => $user ?? $this->admin);

        return app(VentaController::class)->store($request);
    }

    private function corte(string $fecha): array
    {
        return app(CortesController::class)->hoy(Request::create('/x', 'GET', ['fecha' => $fecha]))->getData(true);
    }

    public function test_sin_caja_queda_en_su_dia_y_descuenta_inventario(): void
    {
        $res = $this->vender(['fecha_venta' => '2026-12-18']);
        $this->assertSame(201, $res->getStatusCode(), $res->getContent());

        $venta = Venta::query()->firstOrFail();
        $this->assertNull($venta->caja_id);
        $this->assertNotNull($venta->capturada_at);
        $this->assertSame('2026-12-18', $venta->created_at->copy()->setTimezone(Fechas::tz())->toDateString());
        $this->assertSame(3, $this->producto->fresh()->stock);
        $this->assertStringContainsString('18/12/2026', InventarioMovimiento::query()->where('tipo', 'venta')->first()->nota);

        $this->assertEquals(180, $this->corte('2026-12-18')['ventas_totales']);
        $this->assertEquals(0, $this->corte('2026-12-20')['ventas_totales']);
    }

    public function test_reporte_por_dia_usa_el_dia_de_la_venta_no_el_de_captura(): void
    {
        $this->assertSame(201, $this->vender(['fecha_venta' => '2026-12-18'])->getStatusCode());

        $r = app(\App\Http\Controllers\Api\ReportesController::class)->ventasPorDia(
            Request::create('/x', 'GET', ['fecha_inicio' => '2026-12-15', 'fecha_fin' => '2026-12-20'])
        )->getData(true);

        $this->assertSame(['2026-12-18'], array_column($r, 'fecha'));
        $this->assertEquals(180, $r[0]['monto']); // 2 piezas × $90
    }

    public function test_corte_por_periodo_suma_por_dia_y_resta_pagos_a_proveedores(): void
    {
        $this->assertSame(201, $this->vender(['fecha_venta' => '2026-12-16'])->getStatusCode());
        $this->assertSame(201, $this->vender(['fecha_venta' => '2026-12-18'], 1)->getStatusCode());
        $pago = new \App\Models\PagoProveedor(['concepto' => 'Mercancía', 'monto' => 30, 'metodo_pago' => 'efectivo', 'user_id' => $this->admin->id]);
        $pago->created_at = Fechas::inicioDia('2026-12-17')->addHours(18); // jueves 17, mediodía MX
        $pago->save();

        $r = app(CortesController::class)->periodo(Request::create('/x', 'GET', ['fecha_inicio' => '2026-12-14', 'fecha_fin' => '2026-12-20']))->getData(true);

        $this->assertCount(7, $r['por_dia']);
        $this->assertSame(2, $r['num_ventas']);
        $this->assertEquals(270, $r['efectivo']);
        $this->assertEquals(30, $r['pagos_proveedores']);
        $this->assertEquals(240, $r['efectivo_neto']);
        $dias = array_column($r['por_dia'], null, 'fecha');
        $this->assertEquals(180, $dias['2026-12-16']['ventas_totales']);
        $this->assertEquals(-30, $dias['2026-12-17']['efectivo_neto']);
        $this->assertEquals(90, $dias['2026-12-18']['efectivo']);

        $this->assertSame(422, app(CortesController::class)->periodo(Request::create('/x', 'GET', ['fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-12-20']))->getStatusCode());
    }

    public function test_no_toca_la_caja_abierta_de_hoy(): void
    {
        $caja = Caja::query()->create(['empresa_id' => $this->admin->empresa_id, 'user_id' => $this->admin->id, 'fondo_inicial' => 0, 'abierta_at' => now(), 'estado' => 'abierta']);
        $this->vender(['fecha_venta' => '2026-12-19']);
        $this->assertEquals(0, (float) $caja->fresh()->total_ventas);
        $this->assertNull(Venta::query()->first()->caja_id);
    }

    public function test_sin_descontar_no_mueve_existencias_ni_al_vender_ni_al_cancelar(): void
    {
        $res = $this->vender(['fecha_venta' => '2026-12-18', 'descontar_stock' => false], 8); // más que el stock actual
        $this->assertSame(201, $res->getStatusCode(), $res->getContent());
        $this->assertSame(5, $this->producto->fresh()->stock);

        $this->cancelar();
        $this->assertSame(5, $this->producto->fresh()->stock);
    }

    public function test_cancelar_regresa_lo_que_si_se_desconto(): void
    {
        $this->vender(['fecha_venta' => '2026-12-18']);
        $this->cancelar();
        $this->assertSame(5, $this->producto->fresh()->stock);
        $this->assertEquals(0, $this->corte('2026-12-18')['ventas_totales']);
    }

    public function test_rechaza_hoy_futuro_muy_viejo_y_a_quien_no_es_admin(): void
    {
        // Ya es 21 en UTC, pero para el negocio sigue siendo 20.
        foreach (['2026-12-20', '2026-12-21', '2025-12-01'] as $fecha) {
            $this->assertSame(422, $this->vender(['fecha_venta' => $fecha])->getStatusCode(), $fecha);
        }

        $cajero = User::query()->create(['name' => 'Cajero', 'email' => 'cajero@example.test', 'password' => 'secret123', 'empresa_id' => $this->admin->empresa_id]);
        $this->assertSame(403, $this->vender(['fecha_venta' => '2026-12-18'], 1, $cajero)->getStatusCode());
        $this->assertSame(0, Venta::query()->count());

        // Con el permiso (no admin) sí puede.
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'ventas dia anterior', 'guard_name' => 'web']);
        $cajero->givePermissionTo('ventas dia anterior');
        $this->assertSame(201, $this->vender(['fecha_venta' => '2026-12-18'], 1, $cajero->fresh())->getStatusCode());
    }

    public function test_venta_de_hoy_sigue_pidiendo_caja(): void
    {
        $this->assertSame(422, $this->vender([])->getStatusCode());
    }

    public function test_listado_por_dia_trae_totales_de_todo_el_filtro_sin_canceladas(): void
    {
        foreach (['2026-12-18', '2026-12-18', '2026-12-18', '2026-12-17'] as $fecha) {
            $this->vender(['fecha_venta' => $fecha], 1);
        }
        $this->cancelar(); // la primera capturada: del 18

        $r = app(VentaController::class)->index(Request::create('/x', 'GET', [
            'fecha_inicio' => '2026-12-18', 'fecha_fin' => '2026-12-18', 'per_page' => 1,
        ]))->getData(true);

        $this->assertCount(1, $r['data']);
        $this->assertSame(3, $r['total']);
        $this->assertEquals(['ventas' => 2, 'monto' => 180], $r['resumen']);
    }

    private function cancelar(): void
    {
        $request = Request::create('/x', 'POST');
        $request->setUserResolver(fn () => $this->admin);
        app(VentaController::class)->cancelar(Venta::query()->orderBy('id')->firstOrFail(), $request);
    }
}
