<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\ImportacionProducto;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\InventarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Importar Excel sin duplicar, vista previa y revertir una carga. */
class ImportacionProductosTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->empresa = $this->entrar('t-imp');
    }

    private function entrar(string $slug): Empresa
    {
        $empresa = Empresa::query()->create([
            'nombre' => $slug, 'slug' => $slug, 'email' => "{$slug}@example.test",
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10),
        ]);
        app()->instance('tenant_id', $empresa->id);
        $user = User::query()->create(['name' => 'Ana', 'email' => "u-{$slug}@example.test", 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        $perms = ['ver productos', 'gestionar productos'];
        foreach ($perms as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $user->givePermissionTo($perms);
        Sanctum::actingAs($user);

        return $empresa;
    }

    private function importar(array $filas, array $extra = []): array
    {
        return $this->postJson('/api/productos/importar', ['productos' => $filas, 'archivo' => 'x.xlsx'] + $extra)->assertOk()->json();
    }

    private function revertir(int $id): array
    {
        $plan = $this->getJson("/api/importaciones-productos/{$id}")->assertOk()->json();
        $hecho = $this->postJson("/api/importaciones-productos/{$id}/revertir")->assertOk()->json();
        $this->assertSame($plan, $hecho); // lo que se avisa es lo que se hace

        return $hecho;
    }

    private function mover(Producto $p, int $cantidad, string $tipo): void
    {
        InventarioService::con(['tipo' => $tipo], fn () => Producto::find($p->id)->increment('stock', $cantidad));
    }

    public function test_recargar_el_mismo_archivo_no_duplica(): void
    {
        $filas = [
            ['nombre' => 'Con código', 'codigo_barras' => '075012', 'precio' => 10, 'stock' => 5],
            ['nombre' => 'Sin código', 'precio' => 20, 'stock' => 3],
        ];
        $this->assertSame(2, $this->importar($filas)['creados']);
        $r = $this->importar([['codigo_barras' => '75012'] + $filas[0], ['nombre' => ' sin  CÓDIGO ', 'precio' => 22]]);

        $this->assertSame([0, 2, []], [$r['creados'], $r['actualizados'], $r['errores']]);
        $this->assertSame(2, Producto::count());
        $this->assertNotNull(Producto::firstWhere('codigo_barras', '075012')); // no se pierde el cero
        $sin = Producto::firstWhere('precio', 22);
        $this->assertSame(3, (int) $sin->stock);

        // Ahora el archivo ya trae el código: se le pone al que no tenía.
        $this->importar([['nombre' => 'Sin código', 'codigo_barras' => '999']]);
        $this->assertSame('999', $sin->fresh()->codigo_barras);
        $this->assertSame(2, Producto::count());
    }

    public function test_lo_que_no_viene_no_se_toca_y_los_renglones_malos_no_frenan(): void
    {
        $p = Producto::create(['nombre' => 'A', 'codigo_barras' => '1', 'precio' => 10, 'precio_compra' => 4, 'stock' => 7, 'stock_minimo' => 2, 'activo' => false]);
        Producto::create(['nombre' => 'Gemelo', 'precio' => 1]);
        Producto::create(['nombre' => 'Gemelo', 'precio' => 2]);

        $r = $this->importar([
            ['fila' => 5, 'nombre' => 'A', 'codigo_barras' => '1', 'precio' => 12],
            ['fila' => 6, 'nombre' => 'Gemelo', 'precio' => 5],
            ['fila' => 7, 'nombre' => 'Malo', 'precio' => -1],
            ['fila' => 8, 'nombre' => 'Otra vez', 'codigo_barras' => '1', 'precio' => 99],
        ]);

        $this->assertSame([6, 7, 8], array_column($r['errores'], 'fila'));
        $p->refresh();
        $this->assertSame(['12.00', '4.00', 7, 2, false], [$p->precio, $p->precio_compra, (int) $p->stock, (int) $p->stock_minimo, $p->activo]);
    }

    public function test_solo_busca_en_la_sucursal_donde_se_importa(): void
    {
        [$a, $b] = array_map(fn ($n) => Sucursal::create(['empresa_id' => $this->empresa->id, 'nombre' => $n, 'es_principal' => $n === 'A', 'activo' => true]), ['A', 'B']);
        $rol = \Spatie\Permission\Models\Role::findOrCreate('r', 'web')->id;
        auth()->user()->sucursales()->attach([$a->id => ['role_id' => $rol], $b->id => ['role_id' => $rol]]);
        $p = Producto::create(['nombre' => 'X', 'codigo_barras' => '1', 'precio' => 10, 'stock' => 5, 'sucursal_id' => $a->id]);

        $r = $this->withHeader('X-Sucursal-ID', (string) $b->id)->postJson('/api/productos/importar', ['productos' => [['nombre' => 'X', 'codigo_barras' => '1', 'precio' => 50]]])->assertOk()->json();

        $this->assertSame(1, $r['creados']);
        $this->assertSame([$a->id, '10.00'], [$p->fresh()->sucursal_id, $p->fresh()->precio]);
        $this->withHeader('X-Sucursal-ID', (string) $a->id)->getJson('/api/importaciones-productos')->assertOk()->assertJsonCount(0);
    }

    public function test_vista_previa_no_guarda_nada(): void
    {
        Producto::create(['nombre' => 'A', 'codigo_barras' => '1', 'precio' => 10, 'stock' => 7]);
        Producto::create(['nombre' => 'B', 'precio' => 5]);

        $this->postJson('/api/productos/importar/previa', ['productos' => [
            ['fila' => 2, 'nombre' => 'A', 'codigo_barras' => '1', 'precio' => 1, 'stock' => 70, 'categoria' => 'Nueva'],
            ['fila' => 3, 'nombre' => 'B', 'precio' => 5],
            ['fila' => 4, 'nombre' => 'C'],
            ['fila' => 5, 'nombre' => 'c'],
        ]])->assertOk()->assertJson([
            'nuevos' => 1, 'actualizados' => 1, 'sin_cambios' => 1, 'sin_precio' => 1,
            'cambios' => [['fila' => 2, 'cambios' => ['precio' => [10, 1], 'stock' => [7, 70], 'categoria' => [null, 'Nueva']]]],
            'errores' => [['fila' => 5]],
            'catalogos_nuevos' => ['categoria' => ['Nueva'], 'marca' => [], 'proveedor' => []],
        ]);
        $this->assertSame([2, 0, 0], [Producto::count(), Categoria::count(), ImportacionProducto::count()]);
    }

    public function test_revertir_deja_todo_como_estaba(): void
    {
        $cat = Categoria::create(['nombre' => 'Buena']);
        $prov = Proveedor::create(['nombre' => 'P']);
        $p = Producto::create(['nombre' => 'A', 'codigo_barras' => '1', 'precio' => 10, 'precio_compra' => 4, 'stock' => 10, 'categoria_id' => $cat->id, 'proveedor_id' => $prov->id]);

        Producto::create(['nombre' => 'Igual', 'precio' => 3]);
        $id = $this->importar([
            ['nombre' => 'Igual', 'precio' => 3],
            ['nombre' => 'Mal', 'codigo_barras' => '1', 'precio' => 1, 'precio_compra' => 9, 'stock' => 50, 'categoria' => 'Mala', 'marca' => 'M', 'proveedor' => 'Q', 'otros_proveedores' => 'R'],
        ])['importacion_id'];
        // Segunda parte del mismo archivo.
        $this->importar([['nombre' => 'Nuevo', 'precio' => 5, 'stock' => 4, 'categoria' => 'Mala2']], ['importacion_id' => $id]);
        $this->getJson('/api/importaciones-productos')->assertOk()->assertJsonCount(1)->assertJsonPath('0.creados', 1)->assertJsonPath('0.actualizados', 1);

        $this->mover($p, -3, 'venta');
        $r = $this->revertir($id);

        $this->assertSame([1, 1, 0], [$r['eliminar'], $r['restaurar'], $r['conservar']]); // «Igual» no cambió: no cuenta
        $p->refresh();
        $this->assertSame(['A', '10.00', '4.00', 7, $cat->id, null, $prov->id], [$p->nombre, $p->precio, $p->precio_compra, (int) $p->stock, $p->categoria_id, $p->marca_id, $p->proveedor_id]);
        $this->assertSame(['P' => 4.0], $p->proveedores->mapWithKeys(fn ($x) => [$x->nombre => (float) $x->pivot->ultimo_costo])->all());
        $this->assertSame(2, Producto::count());
        $this->assertSame([1, 0, 1], [Categoria::count(), Marca::count(), Proveedor::count()]);

        $this->postJson("/api/importaciones-productos/{$id}/revertir")->assertStatus(422); // una sola vez
        $this->postJson('/api/productos/importar', ['productos' => [['nombre' => 'Z']], 'importacion_id' => $id])->assertNotFound();
    }

    public function test_revertir_respeta_ventas_y_cambios_a_mano(): void
    {
        $p = Producto::create(['nombre' => 'A', 'codigo_barras' => '1', 'precio' => 10, 'stock' => 10]);
        $id = $this->importar([
            ['nombre' => 'A', 'codigo_barras' => '1', 'precio' => 1, 'stock_minimo' => 8, 'stock' => 50],
            ['nombre' => 'Vendido', 'precio' => 5, 'stock' => 4],
            ['nombre' => 'Editado', 'precio' => 5],
            ['nombre' => 'Borrado', 'precio' => 5],
        ])['importacion_id'];

        $p->refresh()->update(['precio' => 15, 'stock' => 20]); // precio y conteo a mano
        $this->mover(Producto::firstWhere('nombre', 'Vendido'), -1, 'venta');
        Producto::firstWhere('nombre', 'Editado')->update(['precio' => 6]);
        Producto::firstWhere('nombre', 'Borrado')->delete();

        $r = $this->revertir($id);
        $this->assertSame([0, 1, 2], [$r['eliminar'], $r['restaurar'], $r['conservar']]);
        $this->assertSame(['Vendido', 'Editado'], array_column($r['conservados'], 'nombre'));
        $p->refresh();
        $this->assertSame(['15.00', 20, 0], [$p->precio, (int) $p->stock, (int) $p->stock_minimo]);
    }

    public function test_dos_importaciones_se_revierten_en_cualquier_orden(): void
    {
        $fila = fn ($precio, $stock) => [['nombre' => 'A', 'codigo_barras' => '1', 'precio' => $precio, 'stock' => $stock], ['nombre' => 'N', 'precio' => $precio, 'stock' => $stock]];
        foreach ([[0, 1], [1, 0]] as $orden) {
            Producto::query()->forceDelete();
            $p = Producto::create(['nombre' => 'A', 'codigo_barras' => '1', 'precio' => 10, 'stock' => 10]);
            $ids = [$this->importar($fila(1, 50))['importacion_id'], $this->importar($fila(2, 60))['importacion_id']];

            $primera = $this->revertir($ids[$orden[0]]);
            $this->assertSame($orden[0] === 0 ? 2 : 0, $primera['conservar']);
            $this->assertSame($orden[0] === 0 ? '2.00' : '1.00', $p->fresh()->precio);
            $this->revertir($ids[$orden[1]]);

            $this->assertSame(['10.00', 10], [$p->fresh()->precio, (int) $p->fresh()->stock]);
            $this->assertSame(1, Producto::count());
        }
    }

    public function test_no_se_puede_ver_ni_revertir_la_de_otro_negocio(): void
    {
        $id = $this->importar([['nombre' => 'A', 'precio' => 1]])['importacion_id'];
        $this->entrar('otro');
        $this->getJson("/api/importaciones-productos/{$id}")->assertNotFound();
        $this->postJson("/api/importaciones-productos/{$id}/revertir")->assertNotFound();
    }
}
