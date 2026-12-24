<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ConfiguracionController;
use App\Http\Controllers\Api\ReportesController;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\InventarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use App\Support\Fechas;
use Tests\TestCase;

/**
 * Filtro por categoría en Reportes (ej. "Rezagados"): montos por partida de la
 * categoría (no el ticket completo), productos sin ventas incluidos con su stock,
 * y la categoría se toma del producto ACTUAL (venta_items no la guarda).
 */
class ReportesCategoriaTest extends TestCase
{
    use RefreshDatabase;

    private Categoria $rezagados;
    private Producto $viejo;
    private Producto $sinVentas;

    protected function setUp(): void
    {
        parent::setUp();

        $empresa = Empresa::query()->create(['nombre' => 'Tienda', 'slug' => 'tienda-rep', 'email' => 'rep@example.test']);
        app()->instance('tenant_id', $empresa->id);
        $user = User::query()->create(['name' => 'Admin', 'email' => 'rep-admin@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);

        $general         = Categoria::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'General']);
        $this->rezagados = Categoria::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Rezagados']);

        $normal          = $this->producto($empresa->id, $general->id, 'Normal', 100, 10);
        $this->viejo     = $this->producto($empresa->id, $general->id, 'Viejo', 50, 7);
        $this->sinVentas = $this->producto($empresa->id, $this->rezagados->id, 'Sin ventas', 30, 4);

        // Un ticket mixto: 1 Normal ($100) + 2 Viejo ($50 c/u), pagado en efectivo.
        $venta = Venta::query()->create([
            'empresa_id' => $empresa->id, 'user_id' => $user->id,
            'subtotal' => 200, 'total' => 200, 'tipo_pago' => 'efectivo', 'estado' => 'completada',
        ]);
        $venta->items()->create(['producto_id' => $normal->id, 'nombre_producto' => 'Normal', 'precio_unitario' => 100, 'costo_unitario' => 60, 'cantidad' => 1, 'descuento' => 0, 'subtotal' => 100]);
        $venta->items()->create(['producto_id' => $this->viejo->id, 'nombre_producto' => 'Viejo', 'precio_unitario' => 50, 'costo_unitario' => 20, 'cantidad' => 2, 'descuento' => 0, 'subtotal' => 100]);

        // Después de vender, "Viejo" se mueve a Rezagados: su venta debe contar ahí.
        $this->viejo->update(['categoria_id' => $this->rezagados->id]);
    }

    private function producto(int $empresaId, int $catId, string $nombre, float $precio, int $stock): Producto
    {
        return Producto::query()->create([
            'empresa_id' => $empresaId, 'categoria_id' => $catId, 'nombre' => $nombre,
            'precio' => $precio, 'precio_compra' => $precio / 2, 'stock' => $stock, 'control_stock' => true,
        ]);
    }

    private function llamar(string $metodo, array $params = []): mixed
    {
        $base = ['fecha_inicio' => Fechas::hoy(), 'fecha_fin' => Fechas::hoy()]; // día del negocio, no UTC
        $res  = app(ReportesController::class)->{$metodo}(Request::create('/x', 'GET', $base + $params));
        return $res->getData(true);
    }

    public function test_general_con_categoria_suma_solo_sus_partidas(): void
    {
        $r = $this->llamar('general', ['categoria_id' => $this->rezagados->id]);

        $this->assertSame(1, $r['ventas']['total']);           // el ticket que trae algo de la categoría
        $this->assertEquals(100.0, $r['ventas']['ingresos']);   // solo las 2 piezas de Viejo, no los $200
        $this->assertSame(2, $r['ventas']['unidades']);
        $this->assertEquals(40.0, $r['ganancias']['costo_ventas']);
        $this->assertEquals(100.0, $r['por_pago']['efectivo']);
        $this->assertSame(11, $r['inventario']['unidades']);    // stock de Viejo (7) + Sin ventas (4)
    }

    public function test_general_sin_categoria_no_cambia(): void
    {
        $r = $this->llamar('general');

        $this->assertEquals(200.0, $r['ventas']['ingresos']);
        $this->assertSame(3, $r['ventas']['unidades']);
    }

    public function test_productos_de_categoria_incluye_los_que_no_se_vendieron(): void
    {
        $r = collect($this->llamar('productosTop', ['categoria_id' => $this->rezagados->id]))->keyBy('producto');

        $this->assertSame(['Viejo', 'Sin ventas'], $r->keys()->all());
        $this->assertSame(2, $r['Viejo']['vendidos']);
        $this->assertSame(7, $r['Viejo']['stock']);
        $this->assertSame(0, $r['Sin ventas']['vendidos']);
        $this->assertSame(4, $r['Sin ventas']['stock']);
        $this->assertNull($r['Sin ventas']['ultima_venta']);
    }

    public function test_ventas_por_dia_con_categoria_y_unidades(): void
    {
        $r = $this->llamar('ventasPorDia', ['categoria_id' => $this->rezagados->id]);

        $this->assertCount(1, $r);
        $this->assertEquals(100.0, $r[0]['monto']);
        $this->assertSame(2, $r[0]['unidades']);

        $sinFiltro = $this->llamar('ventasPorDia');
        $this->assertEquals(200.0, $sinFiltro[0]['monto']);   // total cobrado del ticket
        $this->assertSame(3, $sinFiltro[0]['unidades']);
    }

    public function test_reporte_de_categorias_ya_no_truena(): void
    {
        $r = collect($this->llamar('categoriasReporte'))->keyBy('categoria_id');

        $this->assertEquals(100.0, $r[$this->rezagados->id]['ingreso']);
        $this->assertSame(2, $r[$this->rezagados->id]['vendidos']);
    }

    public function test_agotado_cuenta_solo_como_sin_stock(): void
    {
        $this->viejo->update(['stock' => 0, 'stock_minimo' => 5]);
        $this->sinVentas->update(['stock' => 4, 'stock_minimo' => 5]);

        $inv = $this->llamar('general', ['categoria_id' => $this->rezagados->id])['inventario'];

        $this->assertSame(1, $inv['bajo_stock']);
        $this->assertSame(1, $inv['sin_stock']);
        $this->assertSame(4, $inv['unidades']); // el agotado no aporta existencias
    }

    public function test_stock_bajo_usa_el_minimo_general_del_negocio(): void
    {
        $this->viejo->update(['stock' => 1, 'stock_minimo' => 0]);
        $this->sinVentas->update(['stock' => 4, 'stock_minimo' => 0]);
        $bajos = fn () => collect($this->llamar('stockBajo')['bajo_stock'])->pluck('minimo', 'nombre')->all();
        $total = fn () => $this->llamar('general', ['categoria_id' => $this->rezagados->id])['inventario']['bajo_stock'];

        // Sin configurar el mínimo es 1: tener 1 pieza lo cumple.
        $this->assertSame([], $bajos());
        $this->assertSame(0, $total());

        // El negocio lo cambia a 5 (y aparece en su configuración).
        $res = app(ConfiguracionController::class)->update(Request::create('/x', 'PUT', ['inventario' => ['stock_minimo' => 5]]));
        $this->assertSame(5, $res->getData(true)['inventario']['stock_minimo']);
        $this->assertEquals(['Viejo' => 5, 'Sin ventas' => 5], $bajos());
        $this->assertSame(2, $total());

        // El mínimo propio del producto manda sobre el general.
        $this->sinVentas->update(['stock_minimo' => 2]);
        $this->assertSame(['Viejo' => 5], $bajos());

        // Otro negocio no hereda el cambio.
        $otra = Empresa::query()->create(['nombre' => 'Otra', 'slug' => 'otra-rep', 'email' => 'otra-rep@example.test']);
        $this->assertSame(1, InventarioService::stockMinimoGeneral($otra->id));
    }

    public function test_estrellas_producto_categoria_y_permiso(): void
    {
        $user = User::query()->where('email', 'rep-admin@example.test')->first();
        \Spatie\Permission\Models\Permission::findOrCreate('ver dashboard', 'web');
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $q = '?fecha_inicio=' . Fechas::hoy() . '&fecha_fin=' . Fechas::hoy();

        $this->getJson('/api/reportes/estrellas' . $q)->assertForbidden();

        $user->givePermissionTo('ver dashboard'); // el Dashboard también lo usa
        $this->getJson('/api/reportes/estrellas' . $q)->assertOk()
            ->assertJsonPath('total_piezas', 3)
            ->assertJsonPath('producto_piezas.nombre', 'Viejo')       // 2 piezas
            ->assertJsonPath('producto_piezas.porcentaje', 66.7)
            ->assertJsonPath('producto_ingreso.ingreso', 100)
            ->assertJsonPath('categoria.nombre', 'General')            // 100 vs 100: empate, gana la primera
            ->assertJsonPath('categoria.porcentaje', 50)
            ->assertJsonPath('marca', null);
    }

    public function test_filtro_por_empleado_en_reportes_y_ventas(): void
    {
        $empresaId = app('tenant_id');
        $ana = User::query()->where('email', 'rep-admin@example.test')->firstOrFail();
        $belen = User::query()->create(['name' => 'Belen', 'email' => 'belen@example.test', 'password' => 'secret123', 'empresa_id' => $empresaId]);
        User::query()->create(['name' => 'Sin ventas', 'email' => 'nada@example.test', 'password' => 'secret123', 'empresa_id' => $empresaId]);
        $venta = Venta::query()->create([
            'empresa_id' => $empresaId, 'user_id' => $belen->id, 'subtotal' => 50, 'total' => 50, 'tipo_pago' => 'tarjeta', 'estado' => 'completada',
        ]);
        $venta->items()->create(['producto_id' => $this->viejo->id, 'nombre_producto' => 'Viejo', 'precio_unitario' => 50, 'costo_unitario' => 20, 'cantidad' => 1, 'descuento' => 0, 'subtotal' => 50]);

        $de = ['user_id' => $belen->id];
        $r = $this->llamar('general', $de);
        $this->assertSame(1, $r['ventas']['total']);
        $this->assertEquals(50, $r['ventas']['ingresos']);
        $this->assertEquals(30, $r['ganancias']['ganancia_neta']);
        $this->assertEquals(0, $r['por_pago']['efectivo']);
        $this->assertNull($r['meta']);
        $this->assertEquals(250, $this->llamar('general')['ventas']['ingresos']);

        $this->assertEquals(50, $this->llamar('ventasPorDia', $de)[0]['monto']);
        $this->assertCount(1, $this->llamar('productosTop', $de));
        $this->assertEquals(1, collect($this->llamar('productosTop', $de + ['categoria_id' => $this->rezagados->id]))->firstWhere('producto', 'Viejo')['vendidos']);

        \Spatie\Permission\Models\Permission::findOrCreate('ver ventas', 'web');
        \Laravel\Sanctum\Sanctum::actingAs($ana);
        $this->getJson('/api/reportes/empleados')->assertForbidden();
        $ana->givePermissionTo('ver ventas');
        $this->getJson('/api/reportes/empleados')->assertOk()->assertJsonPath('data.*.name', ['Admin', 'Belen']);
        $this->getJson("/api/ventas?user_id={$belen->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('resumen.monto', 50);
    }

    public function test_ventas_y_ganancia_por_categoria_marca_dia_y_cliente(): void
    {
        $empresaId = app('tenant_id');
        $userId = User::query()->value('id');
        $cliente = \App\Models\Cliente::query()->create(['empresa_id' => $empresaId, 'nombre' => 'Lucía', 'telefono' => '5511112222']);
        $venta = fn (array $extra) => Venta::query()->create($extra + [
            'empresa_id' => $empresaId, 'user_id' => $userId, 'cliente_id' => $cliente->id, 'subtotal' => 30, 'total' => 30, 'tipo_pago' => 'efectivo', 'estado' => 'completada',
        ]);
        $libre = $venta([]);
        $libre->items()->create(['producto_id' => null, 'nombre_producto' => 'Venta libre', 'precio_unitario' => 30, 'costo_unitario' => 10, 'cantidad' => 1, 'descuento' => 0, 'subtotal' => 30]);
        $venta(['total' => -10, 'subtotal' => -10, 'devolucion_de_id' => $libre->id]);
        $venta(['estado' => 'cancelada', 'total' => 999]);

        // General: $100 − 60; Rezagados: $100 − 40; la venta libre va sin categoría.
        $r = collect($this->llamar('categoriasReporte'))->keyBy('nombre');
        $this->assertEquals(40, $r['General']['ganancia']);
        $this->assertEquals(60, $r['Rezagados']['ganancia']);
        $this->assertEquals(60, $r['Rezagados']['margen']);
        $this->assertNull($r['Sin categoría']['categoria_id']);
        $this->assertEquals(20, $r['Sin categoría']['ganancia']);
        $this->assertEquals(230, $r->sum('ingreso'));
        $this->assertSame(['Rezagados'], array_column($this->llamar('categoriasReporte', ['categoria_id' => $this->rezagados->id]), 'nombre'));
        $this->assertSame(['Sin marca'], array_column($this->llamar('marcasReporte'), 'nombre'));

        $dia = $this->llamar('ventasPorDia')[0];
        $this->assertEquals(220, $dia['monto']);
        $this->assertEquals(110, $dia['ganancia']);
        $this->assertEquals($this->llamar('general')['ganancias']['ganancia_neta'], $dia['ganancia']);

        $c = $this->llamar('clientesReporte');
        $this->assertSame(1, $c['num_clientes']);
        $this->assertSame('Lucía', $c['clientes'][0]['nombre']);
        $this->assertSame(1, $c['clientes'][0]['compras']);
        $this->assertEquals(20, $c['clientes'][0]['total']);
        $this->assertSame(Fechas::hoy(), $c['clientes'][0]['ultima_compra']);
        $this->assertEquals(['compras' => 1, 'total' => 200], $c['sin_cliente']);
    }

    public function test_horas_empleados_proveedores_y_gastos(): void
    {
        $empresaId = app('tenant_id');
        $admin = User::query()->first();
        $ana = User::query()->create(['name' => 'Ana', 'email' => 'ana-rep@example.test', 'password' => 'secret123', 'empresa_id' => $empresaId]);
        $venta = function (string $local, float $total, array $extra = []) use ($empresaId, $ana) {
            $v = Venta::query()->create($extra + ['empresa_id' => $empresaId, 'user_id' => $ana->id, 'subtotal' => $total, 'total' => $total, 'tipo_pago' => 'efectivo', 'estado' => 'completada']);
            $v->forceFill(['created_at' => \Carbon\Carbon::parse($local, Fechas::tz())->utc()])->save();

            return $v;
        };
        // Lunes 2 de marzo de 2026, 7:30 pm del negocio: en UTC ya es martes.
        $v = $venta('2026-03-02 19:30', 80);
        $v->items()->create(['producto_id' => $this->viejo->id, 'nombre_producto' => 'Viejo', 'precio_unitario' => 40, 'costo_unitario' => 20, 'cantidad' => 2, 'descuento' => 0, 'subtotal' => 80]);
        $venta('2026-03-09 19:05', 20);
        $venta('2026-03-03 12:00', 50, ['capturada_at' => now()]);
        $venta('2026-03-04 11:00', -30, ['devolucion_de_id' => $v->id]);
        $venta('2026-03-05 11:00', 500, ['estado' => 'cancelada']);
        $marzo = ['fecha_inicio' => '2026-02-01', 'fecha_fin' => '2026-03-09'];
        $peticion = fn ($user) => tap(Request::create('/x', 'GET', $marzo), fn ($r) => $r->setUserResolver(fn () => $user));
        $pedir = fn (string $m, $user = null) => app(ReportesController::class)->{$m}($peticion($user))->getData(true);

        $h = $pedir('horasReporte');
        $this->assertEquals([['dia' => 1, 'hora' => 19, 'ventas' => 2, 'monto' => 100]], $h['horas']);
        $this->assertSame(1, $h['sin_hora']);
        $this->assertSame(2, $h['dias'][0]['veces']);          // desde la primera venta (2 de marzo), no desde febrero
        $this->assertEquals(50, $h['dias'][0]['promedio']);
        $this->assertSame(1, $h['dias'][1]['veces']);
        $this->assertEquals(50, $h['dias'][1]['monto']);        // la capturada después sí cuenta en su día

        $e = $pedir('porEmpleado')['data'];
        $this->assertCount(1, $e);
        $this->assertSame(['Ana', 3, 2], [$e[0]['nombre'], $e[0]['ventas'], $e[0]['piezas']]);
        $this->assertEquals(120, $e[0]['total']);
        $this->assertEquals(80, $e[0]['ganancia']);

        $prov = \App\Models\Proveedor::query()->create(['empresa_id' => $empresaId, 'nombre' => 'Mayorista']);
        $this->viejo->update(['proveedor_id' => $prov->id]);
        $p = $this->llamar('proveedoresReporte');
        $this->assertEqualsCanonicalizing(['Mayorista', 'Sin proveedor'], array_column($p, 'nombre'));

        $sucursal = \App\Models\Sucursal::query()->create(['empresa_id' => $empresaId, 'nombre' => 'Centro']);
        $fondo = \App\Models\FondoCaja::query()->create(['empresa_id' => $empresaId, 'sucursal_id' => $sucursal->id, 'nombre' => 'Dueño', 'solo_admin' => true]);
        $gasto = fn (array $d) => \App\Models\MovimientoCaja::query()->create($d + ['empresa_id' => $empresaId, 'sucursal_id' => $sucursal->id, 'tipo' => 'gasto', 'monto' => 10])
            ->forceFill(['created_at' => \Carbon\Carbon::parse('2026-03-02 20:00', Fechas::tz())->utc()])->save();
        $gasto(['motivo' => 'Luz']);
        $gasto(['motivo' => ' luz ', 'monto' => 15]);
        $gasto(['motivo' => 'Renta', 'monto' => 100, 'origen_fondo_id' => $fondo->id]);
        $gasto(['motivo' => 'Error', 'monto' => 999, 'cancelado_at' => now()]);
        $gasto(['tipo' => 'traspaso', 'monto' => 999]);

        $g = $pedir('gastosReporte', $ana);
        $this->assertEquals(25, $g['total']);
        $this->assertTrue($g['ocultos']);
        $this->assertEquals([['motivo' => 'Luz', 'cantidad' => 2, 'monto' => 25]], $g['por_motivo']);

        \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $admin->assignRole('admin');
        $g = $pedir('gastosReporte', $admin);
        $this->assertEquals(125, $g['total']);
        $this->assertFalse($g['ocultos']);
    }
}
