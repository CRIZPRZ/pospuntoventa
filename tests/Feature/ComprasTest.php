<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\Venta;
use App\Services\InventarioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Qué comprar según lo vendido, pedidos a proveedores y mercancía estancada. */
class ComprasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;
    private Proveedor $proveedor;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't', 'email' => 't@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => '2027-12-31']);
        app()->instance('tenant_id', $this->empresa->id);
        $this->hace(100);
        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        foreach (['registrar entradas', 'ver inventario'] as $p) {
            $this->user->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        $this->proveedor = Proveedor::query()->create(['nombre' => 'Bissú', 'telefono' => '7221234567']);
        $this->vender($this->producto('Ancla', 500), 1); // el negocio usa el sistema desde hace 100 días
        $this->hace(0);
        Sanctum::actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hace(int $dias): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 18:00:00')->subDays($dias));
    }

    private function producto(string $nombre, int $stock, array $extra = []): Producto
    {
        return Producto::query()->create($extra + ['nombre' => $nombre, 'precio' => 40, 'precio_compra' => 20, 'stock' => $stock, 'control_stock' => true, 'activo' => true, 'proveedor_id' => $this->proveedor->id ?? null]);
    }

    private function vender(Producto $p, int $cantidad, array $venta = [], ?array $componentes = null): void
    {
        static $n = 0;
        $v = Venta::query()->create($venta + ['folio' => 'V-' . ++$n, 'user_id' => $this->user->id, 'empresa_id' => $this->empresa->id, 'subtotal' => 1, 'total' => 1, 'tipo_pago' => 'efectivo', 'estado' => 'completada']);
        $v->items()->create(['producto_id' => $p->id, 'nombre_producto' => $p->nombre, 'precio_unitario' => 40, 'costo_unitario' => 20, 'cantidad' => $cantidad, 'subtotal' => 1, 'componentes' => $componentes]);
        if (! $componentes && ($venta['estado'] ?? '') !== 'cancelada') {
            InventarioService::con(['tipo' => 'venta'], fn () => $p->fresh()->decrement('stock', $cantidad));
        }
    }

    private function sugerido(string $query = ''): array
    {
        return collect($this->getJson("/api/inventario/compras?{$query}")->assertOk()->json('productos'))->keyBy('nombre')->all();
    }

    public function test_sugiere_segun_lo_vendido_sin_canceladas_y_con_devoluciones(): void
    {
        $this->cuentasCuadran = false; // fija la existencia a mano
        $this->hace(60);
        $labial = $this->producto('Labial', 100);
        $lento = $this->producto('Lento', 50);
        $this->hace(20);
        $this->vender($labial, 70);
        $this->vender($labial, 40, ['estado' => 'cancelada']);
        $this->vender($labial, -10); // devolución
        $this->vender($lento, 1);
        $this->hace(0);
        $labial->update(['stock' => 5]);

        $r = $this->sugerido('dias_venta=30&dias_compra=7');
        $this->assertSame(['Labial'], array_keys($r)); // Lento tiene de sobra
        $this->assertSame(60, $r['Labial']['vendidas']);
        $this->assertEqualsWithDelta(14, $r['Labial']['por_semana'], 0.4);
        $this->assertEqualsWithDelta(9, $r['Labial']['pedir'], 1);
        $this->assertSame('Bissú', $r['Labial']['proveedor']['nombre']);
        $this->assertGreaterThan(20, $this->sugerido('dias_compra=15')['Labial']['pedir']);
    }

    public function test_lo_que_se_acabo_pronto_no_parece_venderse_poco(): void
    {
        $this->hace(60);
        $p = $this->producto('Rímel', 20);
        $this->hace(30);
        $this->vender($p, 10);
        $this->hace(20);
        $this->vender($p, 10); // agotado: 20 piezas en 10 días, 14 por semana
        $this->hace(0);

        $r = $this->sugerido()['Rímel'];
        $this->assertEqualsWithDelta(14, $r['por_semana'], 1.5);
        $this->assertGreaterThanOrEqual(13, $r['pedir']);
    }

    public function test_kit_cuenta_como_venta_de_sus_piezas_y_no_se_sugiere_el_kit(): void
    {
        $this->hace(40);
        $pieza = $this->producto('Esponja', 1);
        $kit = $this->producto('Kit', 0, ['es_kit' => true]);
        $this->hace(10);
        $this->vender($kit, 15, [], [['producto_id' => $pieza->id, 'nombre' => 'Esponja', 'cantidad' => 2, 'costo' => 20]]);
        $this->hace(0);

        $r = $this->sugerido();
        $this->assertSame(['Esponja'], array_keys($r));
        $this->assertSame(30, $r['Esponja']['vendidas']);
        $this->assertNotContains('Esponja', array_column($this->getJson('/api/inventario/estancada')->json('productos'), 'nombre'));
    }

    public function test_agotado_sin_ventas_solo_se_cuenta(): void
    {
        $this->producto('Olvidado', 0);
        $this->getJson('/api/inventario/compras')->assertOk()->assertJsonPath('productos', [])->assertJsonPath('agotados_sin_ventas', 1)->assertJsonPath('dias_con_datos', 0);
    }

    public function test_pedido_en_camino_deja_de_sugerirse_y_al_recibir_entra_al_inventario(): void
    {
        $this->hace(40);
        $p = $this->producto('Labial', 30);
        $this->hace(10);
        $this->vender($p, 30);
        $this->hace(0);
        $pedir = $this->sugerido()['Labial']['pedir'];

        $id = $this->postJson('/api/inventario/pedidos-proveedor', ['proveedor_id' => $this->proveedor->id, 'items' => [['producto_id' => $p->id, 'cantidad' => $pedir]]])
            ->assertCreated()->assertJsonPath('folio', 'C-000001')->assertJsonPath('items.0.costo', 20)->json('id');
        $this->assertSame(0, (int) $p->fresh()->stock);
        $this->assertSame([], $this->sugerido());
        $this->getJson('/api/inventario/pedidos-proveedor')->assertOk()->assertJsonCount(1, 'pendientes');

        $recibir = fn (int $n) => $this->postJson("/api/inventario/pedidos-proveedor/{$id}/recibir", ['actualizar_costo' => true, 'items' => [['producto_id' => $p->id, 'cantidad' => $n, 'costo_unitario' => 22]]]);
        $recibir(0)->assertStatus(422);
        $recibir(3)->assertOk()->assertJsonPath('estado', 'recibido')->assertJsonPath('entrada.total_piezas', 3);
        $this->assertSame([3, 22.0], [(int) $p->fresh()->stock, (float) $p->fresh()->precio_compra]);
        $this->assertDatabaseHas('inventario_movimientos', ['producto_id' => $p->id, 'tipo' => 'entrada', 'nota' => 'Pedido C-000001']);
        $recibir(3)->assertStatus(422); // no entra dos veces
        $this->postJson("/api/inventario/pedidos-proveedor/{$id}/cancelar")->assertStatus(422);
        $this->assertSame($pedir - 3, $this->sugerido()['Labial']['pedir']); // lo que faltó se vuelve a pedir
    }

    public function test_cancelar_pedido_y_productos_ajenos(): void
    {
        $p = $this->producto('Labial', 1);
        $otro = $this->producto('Otro', 1);
        $id = $this->postJson('/api/inventario/pedidos-proveedor', ['items' => [['producto_id' => $p->id, 'cantidad' => 2]]])->assertCreated()->json('id');
        $this->postJson("/api/inventario/pedidos-proveedor/{$id}/recibir", ['items' => [['producto_id' => $otro->id, 'cantidad' => 2]]])->assertStatus(422);
        $this->postJson("/api/inventario/pedidos-proveedor/{$id}/cancelar")->assertOk();
        $this->assertSame(1, (int) $p->fresh()->stock);

        $ajena = Empresa::query()->create(['nombre' => 'B', 'slug' => 'b', 'email' => 'b@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => '2027-12-31']);
        $deOtro = Producto::withoutGlobalScopes()->create(['empresa_id' => $ajena->id, 'nombre' => 'X', 'precio' => 1, 'stock' => 1]);
        $this->postJson('/api/inventario/pedidos-proveedor', ['items' => [['producto_id' => $deOtro->id, 'cantidad' => 1]]])->assertStatus(422);
    }

    public function test_mercancia_estancada(): void
    {
        $this->hace(95);
        $nunca = $this->producto('Nunca', 10);
        $viejo = $this->producto('Viejo', 6);
        $movido = $this->producto('Movido', 10);
        $resurtido = $this->producto('Resurtido', 1);
        $this->producto('Agotado', 0);
        $this->hace(70);
        $this->vender($viejo, 1);
        $this->vender($resurtido, 1);
        $this->hace(5);
        $this->vender($movido, 1);
        $resurtido->fresh()->update(['stock' => 8]);
        $this->producto('Recién llegado', 9);
        $this->hace(0);

        $r = $this->getJson('/api/inventario/estancada?dias=60')->assertOk();
        $this->assertSame(['Ancla', 'Nunca', 'Viejo'], array_column($r->json('productos'), 'nombre')); // por dinero parado
        $this->assertSame([null, 95, 200], [$r->json('productos.1.ultima_venta'), $r->json('productos.1.dias'), $r->json('productos.1.parado')]);
        $this->assertSame([70, 100], [$r->json('productos.2.dias'), $r->json('productos.2.parado')]);
        $this->assertSame(2, count($this->getJson('/api/inventario/estancada?dias=90')->json('productos')));
        $this->assertSame(0, $r->json('resumen.sin_costo'));
    }

    public function test_productos_negados_entran_a_la_sugerencia_y_se_cierran_al_llegar(): void
    {
        $agotado = $this->producto('Rímel', 0);
        $kit = Producto::query()->create(['nombre' => 'Kit', 'precio' => 1, 'es_kit' => true]);
        $url = '/api/inventario/negados';
        $this->postJson($url, ['piezas' => 1])->assertStatus(422);
        $this->postJson($url, ['producto_id' => $kit->id, 'piezas' => 1])->assertStatus(422);

        $this->assertArrayNotHasKey('Rímel', $this->sugerido());
        $this->postJson($url, ['producto_id' => $agotado->id, 'piezas' => 2])->assertCreated();
        $this->postJson($url, ['nombre' => ' rímel ', 'piezas' => 3])->assertCreated()->assertJsonPath('producto_id', $agotado->id);
        $this->postJson($url, ['nombre' => 'Delineador verde', 'piezas' => 1])->assertCreated();
        $this->postJson($url, ['nombre' => 'delineador VERDE', 'piezas' => 1])->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonCount(2)->assertJsonFragment(['nombre' => 'Rímel', 'piezas' => 5, 'veces' => 2])
            ->assertJsonFragment(['nombre' => 'Delineador verde', 'piezas' => 2, 'producto' => null]);

        // Sin ventas en el periodo, pero lo pidieron: se sugieren esas piezas.
        $s = $this->sugerido()['Rímel'];
        $this->assertSame([5, 0, ['piezas' => 5, 'veces' => 2]], [$s['pedir'], $s['por_semana'], $s['negadas']]);

        // Cancelar una venta no es mercancía nueva; una entrada sí. Dar de alta el que no existía también lo quita.
        InventarioService::con(['tipo' => 'cancelacion'], fn () => $agotado->fresh()->increment('stock'));
        $this->getJson($url)->assertJsonCount(2);
        $this->postJson('/api/inventario/entradas', ['items' => [['producto_id' => $agotado->id, 'cantidad' => 5]]])->assertCreated();
        $this->getJson($url)->assertJsonCount(1);
        $this->producto('Delineador Verde', 4);
        $this->getJson($url)->assertJsonCount(0);

        $id = $this->postJson($url, ['nombre' => 'Otro', 'piezas' => 1])->json('id');
        $this->postJson("{$url}/{$id}/quitar")->assertOk();
        $this->getJson($url)->assertJsonCount(0);
    }

    public function test_ya_fui_a_surtir_quita_lo_de_la_lista_y_conserva_lo_nuevo(): void
    {
        $url = '/api/inventario/negados';
        $pedir = fn (string $n) => ['id' => $this->postJson($url, ['nombre' => $n, 'piezas' => 1])->assertCreated()->json('id'), 'veces' => 1];
        $lista = fn () => collect($this->getJson($url)->json())->pluck('lista', 'nombre')->sortKeys()->all();

        [$a, $b, $c] = array_map($pedir, ['A', 'B', 'C']);
        $this->assertSame(['A' => null, 'B' => null, 'C' => null], $lista());
        $pedido = $this->getJson($url)->json('0.updated_at');

        // Se lleva A y B. Mientras compra le piden D, y otra vez B.
        $this->travel(5)->minutes();
        $this->postJson("{$url}/lista", ['negados' => [$a, $b]])->assertOk();
        $this->assertSame(['A' => 'si', 'B' => 'si', 'C' => 'no'], $lista());
        $this->assertSame($pedido, $this->getJson($url)->json('0.updated_at')); // conserva cuándo lo pidieron
        $this->travel(5)->minutes();
        $pedir('D');
        $pedir('b');
        $this->assertSame(['A' => 'si', 'B' => 'nuevo', 'C' => 'no', 'D' => 'nuevo'], $lista());

        // La pantalla no se había enterado de que volvieron a pedir B: ese no se pierde.
        $this->postJson("{$url}/surtir", ['negados' => [$a, $b]])->assertOk()->assertJsonPath('quitados', 1);
        $this->assertSame(['B' => 'nuevo', 'C' => 'no', 'D' => 'nuevo'], $lista());

        // Lo que iba en la lista y no se consiguió queda pendiente, ya sin marcar.
        $this->travel(5)->minutes();
        $this->postJson("{$url}/lista", ['negados' => [['id' => $b['id'], 'veces' => 2], $c]])->assertOk();
        $this->postJson("{$url}/surtir", ['negados' => [['id' => $b['id'], 'veces' => 2]]])->assertJsonPath('quitados', 1);
        $this->assertSame(['C' => 'no', 'D' => 'no'], $lista());
        $this->postJson("{$url}/surtir", ['negados' => []])->assertStatus(422);

        // Otro negocio no puede quitarlos.
        app()->instance('tenant_id', $this->empresa->id + 1);
        $this->assertSame(0, app(\App\Services\ComprasService::class)->surtirNegados([$c], null));
    }

    public function test_el_cajero_anota_negados_pero_no_administra_la_lista(): void
    {
        $cajero = User::query()->create(['name' => 'C', 'email' => 'caj@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        $cajero->givePermissionTo(Permission::findOrCreate('realizar ventas', 'web'));
        Sanctum::actingAs($cajero);
        $id = $this->postJson('/api/inventario/negados', ['nombre' => 'Algo', 'piezas' => 1])->assertCreated()->json('id');
        $this->postJson("/api/inventario/negados/{$id}/quitar")->assertForbidden();
        foreach (['lista', 'surtir'] as $ruta) {
            $this->postJson("/api/inventario/negados/{$ruta}", ['negados' => [['id' => $id, 'veces' => 1]]])->assertForbidden();
        }
        app()->instance('tenant_id', $this->empresa->id + 1);
        $this->assertSame(0, \App\Models\ProductoNegado::count());
    }

    public function test_requiere_permiso(): void
    {
        Sanctum::actingAs(User::query()->create(['name' => 'C', 'email' => 'c@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]));
        foreach (['compras', 'estancada', 'pedidos-proveedor', 'negados'] as $ruta) {
            $this->getJson("/api/inventario/{$ruta}")->assertForbidden();
        }
    }
}
