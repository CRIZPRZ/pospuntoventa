<?php

namespace Tests\Feature;

use App\Events\VentaCompletada;
use App\Http\Controllers\Api\VentaController;
use App\Models\Caja;
use App\Models\Empresa;
use App\Models\EntradaMercancia;
use App\Models\InventarioMovimiento;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Kardex: cada cambio de stock deja un movimiento con existencia antes/después,
 * y las entradas de mercancía surten varios productos en una sola operación.
 */
class KardexInventarioTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;
    private Producto $a;
    private Producto $b;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([VentaCompletada::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda kardex', 'slug' => 'tienda-kardex', 'email' => 'kardex@example.test',
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10),
        ]);
        app()->instance('tenant_id', $this->empresa->id);

        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);

        $this->a = Producto::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Labial', 'precio' => 40, 'precio_compra' => 20, 'stock' => 10, 'control_stock' => true]);
        $this->b = Producto::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Rímel', 'precio' => 80, 'precio_compra' => 35, 'stock' => 0, 'control_stock' => true]);
    }

    private function movs(Producto $p)
    {
        return InventarioMovimiento::where('producto_id', $p->id)->orderBy('id')->get();
    }

    public function test_alta_con_stock_registra_inventario_inicial(): void
    {
        $m = $this->movs($this->a);
        $this->assertCount(1, $m);
        $this->assertSame('inicial', $m[0]->tipo);
        $this->assertSame(10, $m[0]->cantidad);
        $this->assertSame(10, $m[0]->stock_despues);

        $this->assertCount(0, $this->movs($this->b)); // stock 0: nada que registrar
    }

    public function test_venta_y_cancelacion_quedan_en_el_kardex(): void
    {
        $caja = Caja::query()->create(['empresa_id' => $this->empresa->id, 'user_id' => $this->user->id, 'fondo_inicial' => 0, 'abierta_at' => now(), 'estado' => 'abierta']);

        $request = Request::create('/api/ventas', 'POST', [
            'tipo_pago' => 'efectivo', 'subtotal' => 80, 'impuesto' => 0,
            'items' => [['producto_id' => $this->a->id, 'cantidad' => 2, 'precio_unitario' => 40, 'descuento' => 0, 'subtotal' => 80]],
            'pagos' => [['metodo' => 'efectivo', 'monto' => 80, 'cambio' => 0]],
        ]);
        $request->setUserResolver(fn () => $this->user);
        $this->actingAs($this->user);
        $res = app(VentaController::class)->store($request);
        $this->assertSame(201, $res->getStatusCode(), $res->getContent());
        $venta = Venta::findOrFail($res->getData()->id);

        $venta_mov = $this->movs($this->a)->last();
        $this->assertSame('venta', $venta_mov->tipo);
        $this->assertSame(-2, $venta_mov->cantidad);
        $this->assertSame(10, $venta_mov->stock_antes);
        $this->assertSame(8, $venta_mov->stock_despues);
        $this->assertSame($venta->folio, $venta_mov->referencia);
        $this->assertSame($this->user->id, $venta_mov->user_id);

        $cancel = Request::create('/x', 'POST', ['motivo' => 'Cliente se arrepintió']);
        $cancel->setUserResolver(fn () => $this->user);
        app(VentaController::class)->cancelar($venta, $cancel);

        $c = $this->movs($this->a)->last();
        $this->assertSame('cancelacion', $c->tipo);
        $this->assertSame(2, $c->cantidad);
        $this->assertSame(10, $c->stock_despues);
        $this->assertSame('Cliente se arrepintió', $c->nota);
    }

    public function test_editar_stock_queda_como_ajuste_con_motivo(): void
    {
        Permission::findOrCreate('gestionar productos', 'web');
        $this->user->givePermissionTo('gestionar productos');
        Sanctum::actingAs($this->user);

        $this->putJson("/api/productos/{$this->a->id}", [
            'nombre' => 'Labial', 'precio' => 40, 'precio_compra' => 20, 'stock' => 7, 'motivo_stock' => 'Merma: 3 rotos',
        ])->assertOk();

        $m = $this->movs($this->a)->last();
        $this->assertSame('ajuste', $m->tipo);
        $this->assertSame(-3, $m->cantidad);
        $this->assertSame(7, $m->stock_despues);
        $this->assertSame('Merma: 3 rotos', $m->nota);
    }

    public function test_historial_guarda_que_dato_cambio_y_quien(): void
    {
        foreach (['gestionar productos', 'ver inventario'] as $permiso) {
            Permission::findOrCreate($permiso, 'web');
            $this->user->givePermissionTo($permiso);
        }
        Sanctum::actingAs($this->user);
        $url = "/api/productos/{$this->a->id}";
        $cambios = fn () => $this->getJson("/api/inventario/productos/{$this->a->id}/cambios")->assertOk();

        // Cambiar existencias sin motivo no se permite; guardar lo mismo no anota nada.
        $this->putJson($url, ['nombre' => 'Labial', 'precio' => 40, 'stock' => 7])->assertStatus(422)->assertJsonValidationErrors('motivo_stock');
        $this->putJson($url, ['nombre' => 'Labial', 'precio' => 40, 'precio_compra' => '20.00', 'precio_mayoreo' => 0, 'stock_minimo' => 0, 'stock' => 10])->assertOk();
        $cambios()->assertJsonCount(0, 'data');

        // Sin mandar `stock` la existencia se conserva.
        $this->putJson($url, ['nombre' => 'Labial mate', 'precio' => 45.5, 'precio_compra' => 20, 'categoria' => 'Labios'])->assertOk()->assertJsonPath('stock', 10);
        $cambios()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.name', 'Ana')
            ->assertJsonPath('data.0.origen', 'Edición de producto')
            ->assertJsonPath('data.0.movimiento_id', null);
        // Sin comparar el orden de las llaves: MySQL las reacomoda al guardar JSON.
        $this->assertEquals([
            ['campo' => 'Nombre', 'antes' => 'Labial', 'despues' => 'Labial mate'],
            ['campo' => 'Precio de venta', 'antes' => '$40.00', 'despues' => '$45.50'],
            ['campo' => 'Categoría', 'antes' => null, 'despues' => 'Labios'],
        ], $cambios()->json('data.0.cambios'));

        // Existencia y precio en el mismo guardado: el movimiento del kardex trae el otro cambio.
        $this->putJson($url, ['nombre' => 'Labial mate', 'precio' => 50, 'stock' => 8, 'motivo_stock' => 'Merma'])->assertOk();
        $this->getJson("/api/inventario/movimientos?producto_id={$this->a->id}")->assertOk()
            ->assertJsonPath('data.0.nota', 'Merma')
            ->assertJsonPath('data.0.cambios.0.cambios.0.campo', 'Precio de venta')
            ->assertJsonPath('data.0.cambios.0.cambios.0.despues', '$50.00');

        // Surtir con costo nuevo también lo liga a la entrada.
        app(\App\Services\InventarioService::class)->registrarEntrada([['producto_id' => $this->a->id, 'cantidad' => 5, 'costo_unitario' => 22]], null, null, true, $this->user->id);
        $this->assertEquals([['campo' => 'Precio de compra', 'antes' => '$20.00', 'despues' => '$22.00']], $this->movs($this->a)->last()->cambios()->first()->cambios);

        // Eliminarlo queda anotado y el historial se sigue viendo; otro negocio no lo ve.
        $this->deleteJson($url)->assertOk();
        $cambios()->assertJsonPath('data.0.cambios.0.despues', 'Eliminado');
        $otra = Empresa::query()->create(['nombre' => 'Otra', 'slug' => 'otra-kardex', 'email' => 'otra-kardex@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10)]);
        $ajeno = User::query()->create(['name' => 'Ajeno', 'email' => 'ajeno-k@example.test', 'password' => 'secret123', 'empresa_id' => $otra->id]);
        $ajeno->givePermissionTo('ver inventario');
        app()->instance('tenant_id', $otra->id);
        Sanctum::actingAs($ajeno);
        $this->getJson("/api/inventario/productos/{$this->a->id}/cambios")->assertNotFound();
    }

    public function test_entrada_de_mercancia_surte_varios_productos_de_un_jalon(): void
    {
        Permission::findOrCreate('registrar entradas', 'web');
        $this->user->givePermissionTo('registrar entradas');
        Sanctum::actingAs($this->user);
        $prov = Proveedor::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'PinkUP']);

        $res = $this->postJson('/api/inventario/entradas', [
            'proveedor_id' => $prov->id,
            'nota' => 'Surtido semanal',
            'actualizar_costo' => true,
            'items' => [
                ['producto_id' => $this->a->id, 'cantidad' => 5],
                ['producto_id' => $this->b->id, 'cantidad' => 12, 'costo_unitario' => 30],
                ['producto_id' => $this->a->id, 'cantidad' => 1], // repetido: se suma
            ],
        ])->assertCreated();

        $this->assertSame('E-000001', $res->json('folio'));
        $this->assertSame(2, $res->json('total_productos'));
        $this->assertSame(18, $res->json('total_piezas'));
        $this->assertEquals(6 * 20 + 12 * 30, (float) $res->json('total_costo'));

        $this->assertSame(16, (int) $this->a->fresh()->stock);
        $this->assertSame(12, (int) $this->b->fresh()->stock);
        $this->assertEquals(30, (float) $this->b->fresh()->precio_compra); // costo actualizado

        $mb = $this->movs($this->b)->where('tipo', 'entrada')->first();
        $this->assertSame(12, $mb->cantidad);
        $this->assertSame('E-000001', $mb->referencia);
        $this->assertSame(EntradaMercancia::first()->id, $mb->entrada_id);
        // Cambiar el costo no es un movimiento de stock: solo hay 1 renglón de B.
        $this->assertCount(1, $this->movs($this->b));
    }

    public function test_sin_permiso_no_registra_entradas(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/inventario/entradas', ['items' => [['producto_id' => $this->a->id, 'cantidad' => 5]]])
            ->assertForbidden();
        $this->assertSame(10, (int) $this->a->fresh()->stock);
    }

    public function test_no_puede_surtir_productos_de_otra_empresa(): void
    {
        Permission::findOrCreate('registrar entradas', 'web');
        $this->user->givePermissionTo('registrar entradas');
        Sanctum::actingAs($this->user);

        $otra = Empresa::query()->create(['nombre' => 'Otra', 'slug' => 'otra-k', 'email' => 'otra@example.test']);
        $ajeno = Producto::withoutGlobalScopes()->create(['empresa_id' => $otra->id, 'nombre' => 'Ajeno', 'precio' => 1, 'stock' => 1]);

        $this->postJson('/api/inventario/entradas', ['items' => [['producto_id' => $ajeno->id, 'cantidad' => 5]]])
            ->assertStatus(422);
        $this->assertSame(1, (int) Producto::withoutGlobalScopes()->find($ajeno->id)->stock);
    }

    public function test_kardex_y_movimientos_requieren_ver_inventario(): void
    {
        Sanctum::actingAs($this->user);
        $this->getJson('/api/inventario/movimientos')->assertForbidden();

        Permission::findOrCreate('ver inventario', 'web');
        $this->user->givePermissionTo('ver inventario');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->getJson('/api/inventario/movimientos?producto_id=' . $this->a->id)
            ->assertOk()->assertJsonPath('data.0.tipo', 'inicial');
        $this->getJson("/api/inventario/productos/{$this->a->id}/kardex")
            ->assertOk()->assertJsonPath('resumen.entradas', 10)->assertJsonPath('resumen.stock', 10);
    }

    public function test_admin_tiene_acceso_aunque_su_rol_no_tenga_el_permiso(): void
    {
        // Rol admin de la empresa SIN permisos asignados (empresa registrada antes del permiso).
        $roleId = \Illuminate\Support\Facades\DB::table('roles')->insertGetId([
            'name' => 'admin', 'guard_name' => 'web', 'empresa_id' => $this->empresa->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->user->assignRole(\Spatie\Permission\Models\Role::find($roleId));
        Permission::findOrCreate('ver inventario', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs($this->user);

        $this->getJson('/api/inventario/movimientos')->assertOk();
    }

    public function test_ajuste_rapido_desde_kardex_y_busqueda_por_usuario_o_categoria(): void
    {
        foreach (['gestionar productos', 'ver inventario'] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
        $this->user->givePermissionTo(['gestionar productos', 'ver inventario']);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/inventario/ajuste', ['producto_id' => $this->a->id, 'existencia' => 7])
            ->assertStatus(422)->assertJsonValidationErrors('motivo');
        $this->postJson('/api/inventario/ajuste', ['producto_id' => $this->a->id, 'existencia' => 10, 'motivo' => 'Conteo'])
            ->assertStatus(422)->assertJsonValidationErrors('existencia');
        $this->postJson('/api/inventario/ajuste', ['producto_id' => $this->a->id, 'existencia' => 7, 'motivo' => 'Conteo físico'])
            ->assertOk()->assertJsonPath('data.stock', 7);

        $m = $this->movs($this->a)->last();
        $this->assertSame('ajuste', $m->tipo);
        $this->assertSame(-3, (int) $m->cantidad);
        $this->assertSame(10, (int) $m->stock_antes);
        $this->assertSame('Conteo físico', $m->nota);

        // Búsqueda por nombre del usuario que hizo el movimiento
        $this->getJson('/api/inventario/movimientos?q=Ana')->assertOk()->assertJsonPath('data.0.id', $m->id);
        $this->getJson('/api/inventario/movimientos?q=NoExiste')->assertOk()->assertJsonCount(0, 'data');

        $sinPermiso = User::query()->create(['name' => 'Caja', 'email' => 'caja-aj@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        Sanctum::actingAs($sinPermiso);
        $this->postJson('/api/inventario/ajuste', ['producto_id' => $this->a->id, 'existencia' => 1, 'motivo' => 'x'])->assertForbidden();
    }

    public function test_hoja_del_producto_en_piezas_y_pesos_con_filtros(): void
    {
        Permission::findOrCreate('ver inventario', 'web');
        $this->user->givePermissionTo('ver inventario');
        Sanctum::actingAs($this->user);

        // Alta: 10 a $20. Entran 5 a $30, salen 3 a $20 y una salida vieja sin costo guardado.
        $this->travel(1)->days();
        \App\Services\InventarioService::con(['tipo' => 'entrada', 'costo_unitario' => 30], fn () => $this->a->increment('stock', 5));
        \App\Services\InventarioService::con(['tipo' => 'venta', 'costo_unitario' => 20], fn () => $this->a->decrement('stock', 3));
        $this->a->decrement('stock', 1);
        InventarioMovimiento::query()->latest('id')->first()->forceFill(['costo_unitario' => null])->save();

        $url = "/api/inventario/productos/{$this->a->id}/kardex";
        $this->getJson("{$url}?orden=asc")->assertOk()
            ->assertJsonPath('movimientos.data.0.tipo', 'inicial')
            ->assertJsonPath('movimientos.data.3.stock_despues', 11)
            ->assertJsonPath('resumen.entradas', 15)->assertJsonPath('resumen.salidas', 4)
            ->assertJsonPath('resumen.entradas_costo', 350)->assertJsonPath('resumen.salidas_costo', 80)
            ->assertJsonPath('producto.minimo', 1)->assertJsonPath('producto.eliminado', false);

        $hoy = \App\Support\Fechas::hoy();
        $this->getJson("{$url}?fecha_inicio={$hoy}&fecha_fin={$hoy}")->assertOk()
            ->assertJsonCount(3, 'movimientos.data')->assertJsonPath('resumen.entradas', 5);
        $this->getJson("{$url}?tipo=venta")->assertOk()
            ->assertJsonCount(1, 'movimientos.data')->assertJsonPath('resumen.salidas_costo', 60);

        $this->a->delete();
        $this->getJson($url)->assertOk()->assertJsonPath('producto.eliminado', true);
    }
}
