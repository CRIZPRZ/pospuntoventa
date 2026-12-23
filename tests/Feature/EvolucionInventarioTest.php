<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use App\Services\EvolucionInventarioService;
use App\Services\InventarioService;
use App\Support\Fechas;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Valor del inventario por día y qué lo movió. */
class EvolucionInventarioTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = $this->empresa('evo');
        app()->instance('tenant_id', $this->empresa->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function empresa(string $slug): Empresa
    {
        return Empresa::query()->create(['nombre' => $slug, 'slug' => $slug, 'email' => "{$slug}@example.test", 'plan_estado' => 'trial', 'plan_vigente_hasta' => '2027-12-31']);
    }

    private function dia(string $fecha, string $hora = '19:30'): void
    {
        Carbon::setTestNow(Carbon::parse("{$fecha} {$hora}", Fechas::tz())->utc()); // 19:30 aquí ya es mañana en UTC
    }

    private function producto(array $datos = []): Producto
    {
        return Producto::query()->create($datos + ['empresa_id' => $this->empresa->id, 'nombre' => 'Labial', 'precio' => 20, 'precio_compra' => 10, 'stock' => 10, 'activo' => true]);
    }

    private function mover(Producto $p, int $cantidad, string $tipo, ?string $nota = null): void
    {
        InventarioService::con(['tipo' => $tipo, 'nota' => $nota], fn () => $p->fresh()->increment('stock', $cantidad));
    }

    private function evolucion(string $desde, string $hasta): ?array
    {
        return app(EvolucionInventarioService::class)->evolucion($this->empresa->id, null, $desde, $hasta);
    }

    public function test_compras_ventas_y_ajustes_a_mano_cuadran_con_el_inventario(): void
    {
        $this->dia('2026-12-20');
        $p = $this->producto();
        $this->dia('2026-12-21');
        $this->mover($p, 5, 'entrada');
        $this->mover($p, 4, 'ajuste');                    // subió stock a mano: compra
        $this->mover($p, 3, 'ajuste', 'Compra');          // compra
        $this->mover($p, 2, 'ajuste', 'Conteo físico');   // corrección: no es compra
        $this->dia('2026-12-22');
        $this->mover($p, -6, 'venta');
        $this->mover($p, 1, 'devolucion');
        $this->mover($p, -1, 'ajuste', 'Merma');
        $this->producto(['nombre' => 'Nuevo', 'stock' => 2, 'precio' => 50, 'precio_compra' => 30]);

        $r = $this->evolucion('2026-12-21', '2026-12-27'); // la semana aún no termina
        $this->assertSame(['2026-12-21', '2026-12-22'], [$r['desde'], $r['hasta']]);
        $this->assertEquals([10, 100, 200, 100], [$r['inicio']['unidades'], $r['inicio']['costo'], $r['inicio']['venta'], $r['inicio']['ganancia']]);
        $this->assertEquals([12, 120, 240], [$r['compras']['unidades'], $r['compras']['costo'], $r['compras']['venta']]);
        $this->assertEquals([2, 60], [$r['nuevos']['unidades'], $r['nuevos']['costo']]);
        $this->assertEquals([5, 50], [$r['vendido']['unidades'], $r['vendido']['costo']]);
        $this->assertEquals([1, 10], [$r['otros']['unidades'], $r['otros']['costo']]);
        $this->assertEquals([20, 240, 460], [$r['fin']['unidades'], $r['fin']['costo'], $r['fin']['venta']]);
        $this->assertEquals([240, 240], array_column($r['dias'], 'costo'));
        $this->assertTrue($r['aproximado']);
    }

    public function test_la_foto_conserva_los_precios_de_ese_dia_y_no_se_pisa(): void
    {
        $this->dia('2026-12-20');
        $p = $this->producto();
        $this->dia('2026-12-21', '00:05');
        app(EvolucionInventarioService::class)->tomarFoto($this->empresa->id, '2026-12-20');
        $this->dia('2026-12-21');
        $p->fresh()->update(['precio' => 30]);
        app(EvolucionInventarioService::class)->tomarFoto($this->empresa->id, '2026-12-20');

        $r = $this->evolucion('2026-12-21', '2026-12-21');
        $this->assertEquals([200, 300, 100], [$r['inicio']['venta'], $r['fin']['venta'], $r['otros']['venta']]); // subió el precio
        $this->assertFalse($r['aproximado']);
    }

    public function test_arranque_del_kardex_borrados_y_otros_negocios(): void
    {
        $this->dia('2026-12-15');
        $p = $this->producto();
        DB::table('inventario_movimientos')->where('producto_id', $p->id)->update(['nota' => 'Existencia al activar el kardex']);
        $borrado = $this->producto(['nombre' => 'Borrado', 'stock' => 3]);
        $otra = $this->empresa('otra');
        Producto::withoutGlobalScopes()->create(['empresa_id' => $otra->id, 'nombre' => 'Ajeno', 'precio' => 999, 'precio_compra' => 999, 'stock' => 9]);
        $this->dia('2026-12-17');
        $borrado->delete();

        $r = $this->evolucion('2026-12-01', '2026-12-17');
        $this->assertSame('2026-12-15', $r['desde']); // antes no hay datos
        $this->assertEquals([100, 30], [$r['inicio']['costo'], $r['nuevos']['costo']]); // lo que ya había no es nuevo
        $this->assertEquals([130, 130, 100], array_column($r['dias'], 'costo'));
        $this->assertNull($this->evolucion('2026-12-01', '2026-12-10'));
    }

    public function test_endpoint_pide_permiso(): void
    {
        $this->dia('2026-12-20');
        $this->producto();
        $user = User::query()->create(['name' => 'A', 'email' => 'a-evo@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        Sanctum::actingAs($user);
        Permission::findOrCreate('ver reportes', 'web');
        $url = '/api/reportes/evolucion-inventario?fecha_inicio=2026-12-20&fecha_fin=2026-12-20';
        $this->getJson($url)->assertForbidden();
        $user->givePermissionTo('ver reportes');
        $this->getJson($url)->assertOk()->assertJsonPath('data.fin.unidades', 10);
    }
}
