<?php

namespace Tests\Feature;

use App\Events\VentaCompletada;
use App\Http\Controllers\Api\AbonoController;
use App\Http\Controllers\Api\CortesController;
use App\Http\Controllers\Api\FacturacionController;
use App\Http\Controllers\Api\ReportesController;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Empresa;
use App\Models\InventarioMovimiento;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\CajaDineroService;
use App\Services\RepartoDineroService;
use App\Support\Fechas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Devolución de piezas: venta en negativo que resta en el día en que ocurre. */
class DevolucionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Caja $caja;
    private Cliente $cliente;
    private Producto $blusa;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([VentaCompletada::class]);
        $empresa = Empresa::query()->create(['nombre' => 'Dev', 'slug' => 'dev', 'email' => 'dev@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
        app()->instance('tenant_id', $empresa->id);
        $empresa->modulos()->create(['modulo_key' => 'puntos_lealtad', 'activo' => true]);
        Configuracion::query()->create(['empresa_id' => $empresa->id, 'config' => ['loyalty' => [
            'activo' => true, 'modo' => 'total', 'monto_por_punto' => 10, 'puntos_otorgados' => 1, 'valor_punto' => 1,
        ]]]);
        $this->user = User::query()->create(['name' => 'Caja', 'email' => 'dev-caja@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        foreach (['realizar ventas', 'cancelar ventas', 'ver ventas'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $this->user->givePermissionTo(['realizar ventas', 'cancelar ventas', 'ver ventas']);
        Sanctum::actingAs($this->user);
        $this->caja = Caja::query()->create(['empresa_id' => $empresa->id, 'user_id' => $this->user->id, 'fondo_inicial' => 500, 'estado' => 'abierta', 'abierta_at' => now()]);
        $this->cliente = Cliente::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Ana', 'limite_credito' => 5000, 'points_balance' => 50, 'lifetime_points' => 50]);
        $this->blusa = Producto::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Blusa', 'precio' => 100, 'precio_compra' => 40, 'stock' => 10, 'control_stock' => true]);
    }

    private function vender(array $extra = [], int $cantidad = 5): Venta
    {
        $r = $this->postJson('/api/ventas', $extra + [
            'tipo_pago' => 'efectivo', 'items' => [['producto_id' => $this->blusa->id, 'cantidad' => $cantidad]],
        ])->assertCreated();

        return Venta::with('items')->findOrFail($r->json('id'));
    }

    private function devolver(Venta $venta, int $cantidad, array $extra = [], array $item = [])
    {
        return $this->postJson("/api/ventas/{$venta->id}/devolucion", $extra + [
            'metodo' => 'efectivo', 'items' => [$item + ['id' => $venta->items->first()->id, 'cantidad' => $cantidad]],
        ]);
    }

    public function test_devuelve_una_pieza_y_cuadra_caja_stock_corte_y_reportes(): void
    {
        $venta = $this->vender();
        $r = $this->devolver($venta, 1, ['motivo' => 'Talla'])->assertCreated();
        $this->assertSame('D-000001', $r->json('folio'));
        $this->assertEquals(-100, $r->json('total'));
        $this->assertEquals(500, $venta->fresh()->total); // la original no cambia

        $this->assertSame(6, $this->blusa->fresh()->stock);
        $mov = InventarioMovimiento::where('tipo', 'devolucion')->firstOrFail();
        $this->assertSame('Devolución de V-000001: Talla', $mov->nota);

        $caja = $this->caja->fresh();
        $this->assertEquals(400, $caja->total_efectivo);
        $this->assertSame(1, (int) $caja->num_transacciones);
        $this->assertEquals(900, app(CajaDineroService::class)->resumenCaja($caja)['efectivo_esperado']);

        $corte = app(CortesController::class)->hoy(Request::create('/x'))->getData(true);
        $this->assertSame(1, $corte['num_ventas']);
        $this->assertEquals(400, $corte['ventas_totales']);
        $this->assertEquals(400, collect($corte['ventas_departamento'])->sum('monto'));

        $hoy = Fechas::hoy();
        $periodo = app(CortesController::class)->periodo(Request::create('/x', 'GET', ['fecha_inicio' => $hoy, 'fecha_fin' => $hoy]))->getData(true);
        $this->assertSame(1, $periodo['num_ventas']);
        $this->assertEquals(400, $periodo['ventas_totales']);

        $general = app(ReportesController::class)->general(Request::create('/x', 'GET', ['fecha_inicio' => $hoy, 'fecha_fin' => $hoy]))->getData(true);
        $this->assertSame(1, $general['ventas']['total']);
        $this->assertSame(4, $general['ventas']['unidades']);
        $this->assertEquals(400, $general['ventas']['ingresos']);
        $this->assertEquals(240, $general['ganancias']['ganancia_neta']); // 4 × (100 − 40)
        $this->assertEquals(400, $general['por_pago']['efectivo']);

        $dia = app(ReportesController::class)->ventasPorDia(Request::create('/x', 'GET', ['fecha_inicio' => $hoy, 'fecha_fin' => $hoy]))->getData(true);
        $this->assertSame(1, $dia[0]['total']);
        $this->assertEquals(400, $dia[0]['monto']);

        $reparto = app(RepartoDineroService::class)->vendido($hoy, $hoy, null);
        $this->assertSame(1, $reparto['ventas']);
        $this->assertEquals(400, $reparto['total']);

        $this->getJson('/api/ventas')->assertOk()->assertJsonPath('resumen.ventas', 1)->assertJsonPath('resumen.monto', 400);
        $this->assertSame('V-000002', $this->vender([], 1)->folio); // las devoluciones no gastan folios de venta
    }

    public function test_devolucion_de_venta_de_ayer_resta_hoy_y_no_cambia_ayer(): void
    {
        $ayer = now(Fechas::tz())->subDay()->toDateString();
        $venta = $this->vender();
        Venta::whereKey($venta->id)->update(['created_at' => Fechas::inicioDia($ayer)->addHours(12)]);
        $this->devolver($venta, 2)->assertCreated();

        $corte = fn ($f) => app(CortesController::class)->hoy(Request::create('/x', 'GET', ['fecha' => $f]))->getData(true)['ventas_totales'];
        $this->assertEquals(500, $corte($ayer));
        $this->assertEquals(-200, $corte(Fechas::hoy()));
    }

    public function test_no_devuelve_mas_de_lo_vendido_ni_deja_cancelar_despues(): void
    {
        $venta = $this->vender();
        $this->devolver($venta, 6)->assertStatus(422);
        $devolucion = $this->devolver($venta, 4)->assertCreated()->json('id');
        $this->devolver($venta, 2)->assertStatus(422)->assertJsonPath('message', 'De Blusa solo se pueden devolver 1.');
        $this->postJson("/api/ventas/{$venta->id}/cancelar")->assertStatus(422);
        $this->postJson("/api/ventas/{$devolucion}/cancelar")->assertStatus(422);
        $this->devolver(Venta::with('items')->find($devolucion), 1)->assertStatus(422);
        $this->devolver($venta, 1)->assertCreated();
        $this->assertSame(10, $this->blusa->fresh()->stock);
        $this->assertEquals(0, $this->caja->fresh()->total_efectivo);
    }

    public function test_descuento_y_puntos_se_regresan_en_proporcion_sin_perder_centavos(): void
    {
        // 3 × 100 − 10 de descuento de línea = 290; canjea 50 puntos → paga 240, gana 24.
        $venta = $this->vender(['cliente_id' => $this->cliente->id, 'puntos_canjeados' => 50,
            'items' => [['producto_id' => $this->blusa->id, 'cantidad' => 3, 'descuento' => 10]]]);
        $this->assertEquals(240, $venta->total);
        $this->assertSame(24, $this->cliente->fresh()->points_balance);

        $previa = $this->postJson("/api/ventas/{$venta->id}/devolucion/previa", ['items' => [['id' => $venta->items->first()->id, 'cantidad' => 1]]])
            ->assertOk()->json();
        $this->assertEquals(80, $previa['monto']);
        $this->assertSame(1, Venta::count());

        foreach ([1, 2, 3] as $_) {
            $this->devolver($venta, 1)->assertCreated();
        }
        $this->assertEquals(-240, Venta::whereNotNull('devolucion_de_id')->sum('total'));
        $this->assertEquals(0, $this->caja->fresh()->total_efectivo);
        $this->assertSame(50, $this->cliente->fresh()->points_balance); // como antes de comprar
        $this->assertSame(50, $this->cliente->fresh()->lifetime_points);
    }

    public function test_credito_baja_la_deuda_y_solo_regresa_lo_ya_abonado(): void
    {
        $venta = $this->vender(['tipo_pago' => 'credito', 'cliente_id' => $this->cliente->id]);
        $this->user->givePermissionTo(Permission::findOrCreate('gestionar abonos', 'web'));
        $this->postJson('/api/abonos', ['cliente_id' => $this->cliente->id, 'venta_id' => $venta->id, 'monto' => 450, 'metodo_pago' => 'efectivo'])->assertCreated();

        $r = $this->devolver($venta, 1)->assertCreated(); // debe 50: se cancela la deuda y se regresan 50
        $this->assertSame('mixto', $r->json('tipo_pago'));
        $this->assertEquals(0, $this->cliente->fresh()->saldo_credito);
        $this->assertEquals(-50, $this->caja->fresh()->total_efectivo);
        $this->assertEquals(450, $this->caja->fresh()->total_credito);
        $this->assertEquals(900, $this->getJson('/api/caja/actual')->json('efectivo_esperado')); // 500 de fondo + 450 del abono − 50

        $resumen = app(AbonoController::class)->resumen($this->cliente->fresh())->getData(true);
        $this->assertCount(1, $resumen['ventas_pendientes']);
        $this->assertEquals(0, $resumen['ventas_pendientes'][0]['pendiente']);
    }

    public function test_cancelar_una_venta_a_credito_quita_su_deuda(): void
    {
        $credito = ['tipo_pago' => 'credito', 'cliente_id' => $this->cliente->id];
        $a = $this->vender($credito, 3);
        $this->vender($credito, 2);
        $efectivo = $this->vender(['cliente_id' => $this->cliente->id], 1);

        $this->postJson("/api/ventas/{$efectivo->id}/cancelar")->assertOk();
        $this->assertEquals(500, $this->cliente->fresh()->saldo_credito); // de contado: la deuda no cambia
        $this->postJson("/api/ventas/{$a->id}/cancelar")->assertOk();
        $this->postJson("/api/ventas/{$a->id}/cancelar")->assertStatus(422);
        $this->assertEquals(200, $this->cliente->fresh()->saldo_credito);
        $this->assertEquals(200, $this->caja->fresh()->total_credito);
        $this->assertSame(8, $this->blusa->fresh()->stock);
        $this->artisan('cuentas:revisar')->expectsOutputToContain('Todo cuadra')->assertSuccessful();

        $this->cuentasCuadran = false;
        $this->cliente->fresh()->update(['saldo_credito' => 500]); // como quedaban antes
        $this->artisan('cuentas:revisar')->expectsOutputToContain('Deuda de Ana')->assertSuccessful();
    }

    public function test_si_ya_abono_no_se_cancela_y_la_devolucion_le_regresa_su_dinero(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('gestionar abonos', 'web'));
        $venta = $this->vender(['tipo_pago' => 'credito', 'cliente_id' => $this->cliente->id]);
        $this->postJson('/api/abonos', ['cliente_id' => $this->cliente->id, 'monto' => 200, 'metodo_pago' => 'efectivo'])->assertCreated(); // al cliente, sin venta

        $this->postJson("/api/ventas/{$venta->id}/cancelar")->assertStatus(422)->assertJsonFragment(['message' => 'El cliente ya abonó a esta venta. Usa "Devolver productos": quita lo que falta por pagar y te dice cuánto regresarle.']);
        $this->assertSame('completada', $venta->fresh()->estado);
        $this->assertEquals(300, $this->cliente->fresh()->saldo_credito);
        $this->assertSame(5, $this->blusa->fresh()->stock);

        $this->devolver($venta, 5)->assertCreated();
        $this->assertEquals(0, $this->cliente->fresh()->saldo_credito);
        $this->assertEquals(500, $this->getJson('/api/caja/actual')->json('efectivo_esperado')); // entraron 200 y se regresaron
    }

    public function test_reglas_de_dinero_stock_y_factura(): void
    {
        $this->cuentasCuadran = false; // cambia el efectivo de la caja a mano
        $tarjeta = $this->vender(['tipo_pago' => 'tarjeta'], 2);
        $this->devolver($tarjeta, 1, ['metodo' => 'tarjeta'], ['regresar_stock' => false])->assertCreated();
        $this->assertSame(8, $this->blusa->fresh()->stock); // pieza dañada: no regresa
        $this->assertEquals(100, $this->caja->fresh()->total_tarjeta);

        $efectivo = $this->vender([], 1);
        $this->devolver($efectivo, 1, ['metodo' => 'tarjeta'])->assertStatus(422);
        $efectivo->update(['cfdi_uuid' => 'UUID-1', 'cfdi_status' => 'timbrado']);
        $this->devolver($efectivo, 1)->assertStatus(422);
        $efectivo->update(['cfdi_status' => 'cancelado']);

        $this->caja->update(['estado' => 'cerrada']);
        $this->devolver($efectivo, 1)->assertStatus(422)->assertJsonPath('message', 'Abre caja para regresar efectivo.');

        // Caja con poco dinero: no alcanza para regresarlo, pero sí para un cambio (no sale efectivo).
        $this->caja->update(['estado' => 'abierta', 'fondo_inicial' => 0, 'total_efectivo' => 20]);
        $this->devolver($efectivo, 1)->assertStatus(422);
        $this->devolver($efectivo, 1, ['cambio' => true])->assertCreated();
    }

    public function test_pago_mixto_va_a_cada_metodo_y_se_devuelve_o_cancela(): void
    {
        $mixta = fn ($e, $t, $extra = []) => $extra + ['tipo_pago' => 'mixto', 'pagos' => [['metodo' => 'tarjeta', 'monto' => $t], ['metodo' => 'efectivo', 'monto' => $e]]];
        $items = ['items' => [['producto_id' => $this->blusa->id, 'cantidad' => 5]]];
        $this->postJson('/api/ventas', $mixta(100, 300, $items))->assertStatus(422); // no suma 500
        $this->postJson('/api/ventas', $mixta(0, 500, $items))->assertStatus(422);
        $this->postJson('/api/ventas', ['tipo_pago' => 'mixto'] + $items)->assertStatus(422);

        $venta = $this->vender($mixta(350.5, 149.5));
        $this->assertSame(['efectivo', 'tarjeta'], $venta->pagos->pluck('metodo')->all());
        $caja = $this->caja->fresh();
        $this->assertEquals([350.5, 149.5, 500, 1], [$caja->total_efectivo, $caja->total_tarjeta, $caja->total_ventas, $caja->num_transacciones]);

        $hoy = Fechas::hoy();
        $pago = fn ($f = []) => app(ReportesController::class)->general(Request::create('/x', 'GET', $f + ['fecha_inicio' => $hoy, 'fecha_fin' => $hoy]))->getData(true)['por_pago'];
        $this->assertEquals(['efectivo' => 350.5, 'tarjeta' => 149.5, 'credito' => 0, 'anticipo' => 0], $pago());
        $marca = \App\Models\Marca::create(['empresa_id' => $venta->empresa_id, 'nombre' => 'M']);
        $this->blusa->update(['marca_id' => $marca->id]);
        $this->assertEquals(['efectivo' => 350.5, 'tarjeta' => 149.5, 'credito' => 0, 'anticipo' => 0], $pago(['marca_id' => $marca->id]));

        $forma = new \ReflectionMethod(FacturacionController::class, 'buildNormalizedInvoice');
        $this->assertSame('01', $forma->invoke(app(FacturacionController::class), $venta->fresh()->load('items.producto', 'cliente'), [], [])['forma_pago']);

        // A la tarjeta solo se cobraron 149.50.
        $this->devolver($venta, 2, ['metodo' => 'tarjeta'])->assertStatus(422);
        $this->devolver($venta, 1, ['metodo' => 'tarjeta'])->assertCreated();
        $this->devolver($venta, 1, ['metodo' => 'tarjeta'])->assertStatus(422);
        $this->assertEquals(49.5, $this->caja->fresh()->total_tarjeta);

        $otra = $this->vender($mixta(60, 40), 1);
        $this->postJson("/api/ventas/{$otra->id}/cancelar")->assertOk();
        $caja = $this->caja->fresh();
        $this->assertEquals([350.5, 49.5, 400], [$caja->total_efectivo, $caja->total_tarjeta, $caja->total_ventas]);
    }

    public function test_solo_se_factura_lo_que_quedo(): void
    {
        $venta = $this->vender();
        $this->devolver($venta, 2)->assertCreated();
        $metodo = new \ReflectionMethod(FacturacionController::class, 'buildNormalizedInvoice');
        $factura = $metodo->invoke(app(FacturacionController::class), $venta->fresh()->load('items.producto', 'cliente'), [], []);
        $this->assertEquals(3, $factura['items'][0]['cantidad']);
        $this->assertEquals(300, $factura['items'][0]['importe']);
    }

    public function test_sin_permiso_de_cancelar_no_devuelve(): void
    {
        $venta = $this->vender();
        $this->user->revokePermissionTo('cancelar ventas');
        $this->devolver($venta, 1)->assertForbidden();
    }
}
