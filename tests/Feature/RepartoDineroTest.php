<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Reparto de lo vendido entre deudas, gastos fijos y ahorro, y metas de venta. */
class RepartoDineroTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;
    private Sucursal $sucursal;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda reparto', 'slug' => 'tienda-reparto', 'email' => 'reparto@example.test',
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10),
        ]);
        app()->instance('tenant_id', $this->empresa->id);
        $this->sucursal = Sucursal::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Centro', 'activo' => true]);
        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana-rep@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id]);
        foreach (['ver reparto', 'gestionar reparto', 'gestionar configuracion'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $this->user->givePermissionTo(['ver reparto', 'gestionar reparto', 'gestionar configuracion']);
        Sanctum::actingAs($this->user);
    }

    private function venta(float $total, string $estado = 'completada', string $metodo = 'efectivo'): void
    {
        $v = Venta::query()->create([
            'empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'user_id' => $this->user->id,
            'subtotal' => $total, 'total' => $total, 'tipo_pago' => $metodo, 'estado' => $estado,
        ]);
        $v->pagos()->create(['metodo' => $metodo, 'monto' => $total]);
    }

    public function test_gasto_mensual_se_junta_poco_a_poco_y_se_pone_al_corriente(): void
    {
        // Venta grande en noviembre para que alcance lo vendido de cada reparto.
        $v = Venta::query()->create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'user_id' => $this->user->id,
            'subtotal' => 9000, 'total' => 9000, 'tipo_pago' => 'efectivo', 'estado' => 'completada']);
        $v->created_at = Fechas::inicioDia('2026-11-05')->addHours(12);
        $v->save();
        $id = $this->apartado(['nombre' => 'Renta', 'tipo' => 'gasto', 'regla' => 'fijo', 'valor' => 3000, 'frecuencia' => 'mensual']);
        $pide = fn ($d, $h) => $this->getJson("/api/reparto/sugerencia?desde={$d}&hasta={$h}")->assertOk()->json('data.items.0.pide');

        $this->assertEquals(700, $pide('2026-11-01', '2026-11-07')); // 3000 × 7/30
        $this->postJson('/api/reparto/repartos', ['desde' => '2026-11-01', 'hasta' => '2026-11-07', 'items' => [['apartado_id' => $id, 'monto' => 700]]])->assertCreated();
        $this->assertEquals(700, $pide('2026-11-08', '2026-11-14'));   // 1400 esperado − 700 juntado
        $this->assertEquals(2100, $pide('2026-11-22', '2026-11-28'));  // se saltaron semanas: 2800 − 700
        $this->assertEquals(2300, $pide('2026-11-01', '2026-11-30'));  // nunca más de lo que falta al mes
        $this->assertEquals(1935.48, $pide('2026-12-01', '2026-12-20'));  // mes nuevo, ciclo nuevo: 3000 × 20/31
    }

    public function test_ciclos_y_frecuencia_solo_con_monto_fijo(): void
    {
        [$ini, $fin] = \App\Services\RepartoDineroService::ciclo('bimestral', '2026-12-10');
        $this->assertSame(['2026-11-01', '2026-12-31'], [$ini->toDateString(), $fin->toDateString()]);
        [$ini, $fin] = \App\Services\RepartoDineroService::ciclo('bimestral', '2026-01-15');
        $this->assertSame(['2026-01-01', '2026-02-28'], [$ini->toDateString(), $fin->toDateString()]);
        [$ini, $fin] = \App\Services\RepartoDineroService::ciclo('semanal', '2026-12-17');
        $this->assertSame(['2026-12-14', '2026-12-20'], [$ini->toDateString(), $fin->toDateString()]);

        $this->postJson('/api/reparto/apartados', ['nombre' => 'Ahorro', 'tipo' => 'ahorro', 'regla' => 'porcentaje', 'valor' => 10, 'frecuencia' => 'mensual', 'prioridad' => 1])
            ->assertCreated()->assertJsonPath('data.frecuencia', 'reparto');
        $this->postJson('/api/reparto/apartados', ['nombre' => 'Luz', 'tipo' => 'gasto', 'regla' => 'fijo', 'valor' => 600, 'frecuencia' => 'bimestral', 'prioridad' => 2])
            ->assertCreated()->assertJsonPath('data.frecuencia', 'bimestral');
        $this->getJson('/api/reparto/apartados')->assertOk()->assertJsonPath('data.1.ciclo.juntado', 0)->assertJsonPath('data.1.ciclo.falta', 600);
    }

    public function test_al_empezar_otra_semana_se_ve_lo_repartido_la_pasada(): void
    {
        $this->travelTo(Fechas::inicioDia('2026-12-18')->addHours(12));
        $this->venta(1000);
        $id = $this->apartado(['nombre' => 'Renta', 'tipo' => 'gasto', 'regla' => 'fijo', 'valor' => 425, 'frecuencia' => 'semanal']);
        $this->getJson('/api/reparto/apartados')->assertJsonPath('data.0.ciclo_anterior', null);

        $this->travelTo(Fechas::inicioDia('2026-12-23')->addHours(12));
        $this->postJson('/api/reparto/repartos', ['desde' => '2026-12-14', 'hasta' => '2026-12-20', 'items' => [['apartado_id' => $id, 'monto' => 400]]])->assertCreated();
        $a = $this->getJson('/api/reparto/apartados')->assertOk()->json('data.0');
        $this->assertEquals([0, 425], [$a['ciclo']['juntado'], $a['ciclo']['falta']]);
        $this->assertEquals(['2026-12-14', '2026-12-20', 400, 25], [$a['ciclo_anterior']['desde'], $a['ciclo_anterior']['hasta'], $a['ciclo_anterior']['juntado'], $a['ciclo_anterior']['falta']]);
    }

    public function test_guardar_pos_conserva_todos_los_campos_no_solo_las_metas(): void
    {
        // Bug: con reglas `pos.meta_*` validate() descartaba fondo mínimo, IVA, etc.
        $this->putJson('/api/configuracion', ['pos' => ['fondo_minimo_apertura' => '400', 'impuesto' => '8', 'descuento_max' => '15', 'meta_diaria' => '500']])
            ->assertOk()
            ->assertJsonPath('pos.fondo_minimo_apertura', '400')
            ->assertJsonPath('pos.impuesto', '8')
            ->assertJsonPath('pos.descuento_max', '15')
            ->assertJsonPath('pos.meta_diaria', '500');
        $this->putJson('/api/configuracion', ['pos' => ['meta_diaria' => 'abc']])->assertStatus(422);
    }

    public function test_sugerencia_separa_efectivo_tarjeta_y_credito(): void
    {
        $this->venta(300);
        $this->venta(200, 'completada', 'tarjeta');
        $this->venta(50, 'completada', 'credito');
        $this->venta(999, 'cancelada', 'tarjeta');
        $this->apartado(['nombre' => 'Ahorro', 'tipo' => 'ahorro', 'regla' => 'porcentaje', 'valor' => 10]);
        $hoy = Fechas::hoy();

        $this->getJson("/api/reparto/sugerencia?desde={$hoy}&hasta={$hoy}")->assertOk()
            ->assertJsonPath('data.vendido.total', 550)
            ->assertJsonPath('data.vendido.efectivo', 300)
            ->assertJsonPath('data.vendido.tarjeta', 200)
            ->assertJsonPath('data.vendido.credito', 50);
    }

    public function test_pagos_a_proveedores_se_restan_de_lo_que_se_reparte(): void
    {
        $this->venta(1000);
        \App\Models\PagoProveedor::query()->create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id,
            'concepto' => 'Mercancía', 'monto' => 300, 'metodo_pago' => 'efectivo', 'user_id' => $this->user->id]);
        $id = $this->apartado(['nombre' => 'Renta', 'tipo' => 'gasto', 'regla' => 'fijo', 'valor' => 900, 'frecuencia' => 'reparto']);
        $hoy = Fechas::hoy();

        $this->getJson("/api/reparto/sugerencia?desde={$hoy}&hasta={$hoy}")->assertOk()
            ->assertJsonPath('data.vendido.total', 1000)
            ->assertJsonPath('data.vendido.pagos_proveedores', 300)
            ->assertJsonPath('data.vendido.disponible', 700)
            ->assertJsonPath('data.items.0.monto', 700)
            ->assertJsonPath('data.libre', 0);

        $this->postJson('/api/reparto/repartos', ['desde' => $hoy, 'hasta' => $hoy, 'items' => [['apartado_id' => $id, 'monto' => 800]]])
            ->assertStatus(422);
        $this->postJson('/api/reparto/repartos', ['desde' => $hoy, 'hasta' => $hoy, 'items' => [['apartado_id' => $id, 'monto' => 700]]])
            ->assertCreated();
    }

    private function apartado(array $data): int
    {
        return $this->postJson('/api/reparto/apartados', $data + ['prioridad' => 1])->assertCreated()->json('data.id');
    }

    public function test_sugiere_por_prioridad_fijos_porcentajes_y_libre(): void
    {
        $this->venta(6000);
        $this->venta(4000);
        $this->venta(999, 'cancelada');
        $this->apartado(['nombre' => 'Renta', 'tipo' => 'gasto', 'regla' => 'fijo', 'valor' => 1700, 'prioridad' => 1]);
        $this->apartado(['nombre' => 'Préstamo', 'tipo' => 'deuda', 'regla' => 'porcentaje', 'valor' => 30, 'meta' => 20000, 'prioridad' => 2]);
        $this->apartado(['nombre' => 'Inversión', 'tipo' => 'ahorro', 'regla' => 'porcentaje', 'valor' => 10, 'prioridad' => 3]);

        $hoy = Fechas::hoy();
        $r = $this->getJson("/api/reparto/sugerencia?desde={$hoy}&hasta={$hoy}")->assertOk();
        $r->assertJsonPath('data.vendido.total', 10000)
            ->assertJsonPath('data.items.0.monto', 1700)
            ->assertJsonPath('data.items.1.monto', 3000)
            ->assertJsonPath('data.items.2.monto', 1000)
            ->assertJsonPath('data.libre', 4300);
    }

    public function test_si_no_alcanza_se_cubre_lo_mas_urgente_y_la_deuda_no_pide_mas_de_lo_que_falta(): void
    {
        $this->venta(2000);
        $this->apartado(['nombre' => 'Renta', 'tipo' => 'gasto', 'regla' => 'fijo', 'valor' => 1700, 'prioridad' => 1]);
        $this->apartado(['nombre' => 'Sueldos', 'tipo' => 'gasto', 'regla' => 'fijo', 'valor' => 1000, 'prioridad' => 2]);
        $this->apartado(['nombre' => 'Tarjeta', 'tipo' => 'deuda', 'regla' => 'fijo', 'valor' => 500, 'meta' => 100, 'prioridad' => 3]);

        $hoy = Fechas::hoy();
        $items = $this->getJson("/api/reparto/sugerencia?desde={$hoy}&hasta={$hoy}")->json('data.items');
        $this->assertSame([1700, 300, 0], array_map(fn ($i) => (int) $i['monto'], $items));
        $this->assertTrue($items[1]['corto']);
        $this->assertEquals(100, $items[2]['pide']); // la deuda solo pide lo que le falta
    }

    public function test_confirmar_reparto_acumula_en_la_deuda_y_no_deja_repetir_fechas(): void
    {
        $this->venta(10000);
        $deuda = $this->apartado(['nombre' => 'Préstamo', 'tipo' => 'deuda', 'regla' => 'porcentaje', 'valor' => 30, 'meta' => 20000]);
        $hoy = Fechas::hoy();

        $this->postJson('/api/reparto/repartos', ['desde' => $hoy, 'hasta' => $hoy, 'items' => [['apartado_id' => $deuda, 'monto' => 3000]]])->assertCreated();
        $this->getJson('/api/reparto/apartados')->assertJsonPath('data.0.acumulado', 3000)->assertJsonPath('data.0.falta', 17000);

        $this->postJson('/api/reparto/repartos', ['desde' => $hoy, 'hasta' => $hoy, 'items' => [['apartado_id' => $deuda, 'monto' => 100]]])
            ->assertStatus(422)->assertJsonValidationErrors('desde');
    }

    public function test_no_se_reparte_mas_de_lo_vendido_ni_mas_de_lo_que_falta_de_una_deuda(): void
    {
        $this->venta(1000);
        $deuda = $this->apartado(['nombre' => 'Préstamo', 'tipo' => 'deuda', 'regla' => 'fijo', 'valor' => 500, 'meta' => 300]);
        $ahorro = $this->apartado(['nombre' => 'Ahorro', 'tipo' => 'ahorro', 'regla' => 'fijo', 'valor' => 500]);
        $hoy = Fechas::hoy();

        $this->postJson('/api/reparto/repartos', ['desde' => $hoy, 'hasta' => $hoy, 'items' => [['apartado_id' => $ahorro, 'monto' => 1500]]])
            ->assertStatus(422)->assertJsonValidationErrors('items');
        $this->postJson('/api/reparto/repartos', ['desde' => $hoy, 'hasta' => $hoy, 'items' => [['apartado_id' => $deuda, 'monto' => 400]]])
            ->assertStatus(422)->assertJsonValidationErrors('items');
    }

    public function test_borrar_reparto_regresa_lo_acumulado_y_apartado_con_historial_solo_se_desactiva(): void
    {
        $this->venta(1000);
        $ahorro = $this->apartado(['nombre' => 'Ahorro', 'tipo' => 'ahorro', 'regla' => 'fijo', 'valor' => 500]);
        $hoy = Fechas::hoy();
        $id = $this->postJson('/api/reparto/repartos', ['desde' => $hoy, 'hasta' => $hoy, 'items' => [['apartado_id' => $ahorro, 'monto' => 500]]])->json('data.id');

        $this->deleteJson("/api/reparto/apartados/{$ahorro}")->assertOk();
        $this->assertDatabaseHas('apartados_dinero', ['id' => $ahorro, 'activo' => false]);

        $this->deleteJson("/api/reparto/repartos/{$id}")->assertOk();
        $this->getJson('/api/reparto/apartados')->assertJsonPath('data.0.acumulado', 0);
    }

    public function test_deuda_exige_monto_total_y_porcentaje_maximo_100(): void
    {
        $this->postJson('/api/reparto/apartados', ['nombre' => 'X', 'tipo' => 'deuda', 'regla' => 'fijo', 'valor' => 10, 'prioridad' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('meta');
        $this->postJson('/api/reparto/apartados', ['nombre' => 'X', 'tipo' => 'ahorro', 'regla' => 'porcentaje', 'valor' => 120, 'prioridad' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('valor');
    }

    public function test_sin_permiso_no_ve_reparto(): void
    {
        $otro = User::query()->create(['name' => 'Cajero', 'email' => 'caj-rep@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id]);
        Sanctum::actingAs($otro);
        $this->getJson('/api/reparto/apartados')->assertForbidden();
    }

    public function test_avance_de_meta_diaria_y_semanal(): void
    {
        $this->putJson('/api/configuracion', ['pos' => ['meta_diaria' => 5000, 'meta_semanal' => 30000]])->assertOk();
        $this->venta(3200);

        $r = $this->getJson('/api/metas/avance')->assertOk();
        $r->assertJsonPath('data.diaria.vendido', 3200)
            ->assertJsonPath('data.diaria.falta', 1800)
            ->assertJsonPath('data.diaria.porcentaje', 64)
            ->assertJsonPath('data.diaria.cumplida', false)
            ->assertJsonPath('data.semanal.meta', 30000);

        // El cajero también la ve (sin permisos especiales).
        $cajero = User::query()->create(['name' => 'Cajero', 'email' => 'caj-meta@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id]);
        Sanctum::actingAs($cajero);
        $this->getJson('/api/metas/avance')->assertOk()->assertJsonPath('data.diaria.meta', 5000);
    }

    public function test_reporte_general_compara_contra_la_meta_del_periodo(): void
    {
        Permission::findOrCreate('ver reportes', 'web');
        $this->user->givePermissionTo('ver reportes');
        $this->putJson('/api/configuracion', ['pos' => ['meta_diaria' => 1000]])->assertOk();
        $this->venta(1500);
        $hoy = Fechas::hoy();
        $desde = \Carbon\Carbon::parse($hoy)->subDays(2)->toDateString();

        $this->getJson("/api/reportes/general?fecha_inicio={$desde}&fecha_fin={$hoy}")->assertOk()
            ->assertJsonPath('meta.meta', 3000)   // 3 días × 1000
            ->assertJsonPath('meta.vendido', 1500)
            ->assertJsonPath('meta.falta', 1500)
            ->assertJsonPath('meta.base', 'diaria')->assertJsonPath('meta.dias', 3);

        // De lunes a domingo usa la meta semanal, aunque la semana no haya terminado.
        $this->putJson('/api/configuracion', ['pos' => ['meta_diaria' => 1000, 'meta_semanal' => 6000]])->assertOk();
        $lunes = \Carbon\Carbon::parse($hoy)->startOfWeek(\Carbon\Carbon::MONDAY);
        $this->getJson("/api/reportes/general?fecha_inicio={$lunes->toDateString()}&fecha_fin={$lunes->copy()->addDays(6)->toDateString()}")
            ->assertOk()->assertJsonPath('meta.meta', 6000)->assertJsonPath('meta.base', 'semanal')->assertJsonPath('meta.vendido', 1500);
    }

    public function test_primeros_pasos_salen_de_lo_que_existe_en_el_negocio(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        // Otro negocio con usuarios y ventas no debe contar.
        $otra = Empresa::query()->create(['nombre' => 'Otra', 'slug' => 'otra-pasos', 'email' => 'otra-pasos@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10)]);
        User::query()->create(['name' => 'X', 'email' => 'x-pasos@example.test', 'password' => 'secret123', 'empresa_id' => $otra->id]);
        $this->getJson('/api/primeros-pasos')->assertOk()
            ->assertExactJson(['data' => ['empresa' => false, 'producto' => false, 'caja' => false, 'venta' => false, 'equipo' => false]]);

        $this->putJson('/api/configuracion', ['empresa' => ['telefono' => '5512345678']])->assertOk();
        \App\Models\Producto::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'P', 'precio' => 1, 'stock' => 1]);
        \App\Models\Caja::query()->create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'user_id' => $this->user->id, 'fondo_inicial' => 0, 'estado' => 'cerrada', 'abierta_at' => now()]);
        $this->venta(10);
        User::query()->create(['name' => 'Caj', 'email' => 'caj-pasos@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        $this->getJson('/api/primeros-pasos')->assertOk()
            ->assertExactJson(['data' => ['empresa' => true, 'producto' => true, 'caja' => true, 'venta' => true, 'equipo' => true]]);
    }

    public function test_sin_meta_configurada_avance_es_null(): void
    {
        $this->getJson('/api/metas/avance')->assertOk()->assertJsonPath('data.diaria', null)->assertJsonPath('data.semanal', null);
    }
}
