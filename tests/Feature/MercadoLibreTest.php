<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\MeliOrden;
use App\Models\MercadoLibreConfig;
use App\Models\Producto;
use App\Models\ProductoMeli;
use App\Models\ProductoMeliKit;
use App\Models\User;
use App\Services\InventarioService;
use App\Services\MercadoLibreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Mercado Libre para varios negocios: conexión, existencias y ventas que se descuentan una sola vez. */
class MercadoLibreTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $a;
    private Empresa $b;
    private array $ordenes = [];
    private array $enviado = [];
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['services.mercadolibre.client_id' => 'app-1', 'services.mercadolibre.client_secret' => 'sec', 'services.mercadolibre.callback_url' => 'https://api.test/cb', 'app.frontend_url' => 'https://web.test']);
        $this->a = $this->negocio('a', 111);
        $this->b = $this->negocio('b', 222);
        Http::preventStrayRequests();
        Http::fake(function ($req) {
            $url = $req->url();
            if (preg_match('#/orders/search#', $url)) {
                return Http::response(['results' => array_values($this->ordenes)]);
            }
            if (preg_match('#/orders/(\d+)#', $url, $m)) {
                return Http::response($this->ordenes[$m[1]] ?? [], isset($this->ordenes[$m[1]]) ? 200 : 404);
            }
            if ($req->method() === 'PUT' && preg_match('#/items/(\w+)$#', $url, $m)) {
                $this->enviado[] = [$m[1], $req->data(), $req->header('Authorization')[0]];

                return Http::response(['status' => 'active']);
            }
            if (preg_match('#/items\?ids=(.+)$#', $url, $m)) {
                return Http::response(array_map(fn ($id) => ['code' => 200, 'body' => $this->items[$id]], explode(',', urldecode($m[1]))));
            }
            if (str_contains($url, '/oauth/token')) {
                return $req['grant_type'] === 'refresh_token' && $req['refresh_token'] === 'revocado'
                    ? Http::response(['error' => 'invalid_grant'], 400)
                    : Http::response(['access_token' => 'nuevo', 'refresh_token' => 'r2', 'expires_in' => 21600]);
            }
            if (str_contains($url, '/users/me')) {
                return Http::response(['id' => 333, 'nickname' => 'TIENDA_C', 'site_id' => 'MLM']);
            }

            return Http::response([], 500);
        });
    }

    private function negocio(string $slug, ?int $vendedor): Empresa
    {
        $e = Empresa::query()->create(['nombre' => $slug, 'slug' => $slug, 'email' => "$slug@example.test", 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addYear()]);
        if ($vendedor) {
            MercadoLibreConfig::create(['empresa_id' => $e->id, 'seller_id' => $vendedor, 'seller_name' => $slug, 'access_token' => "tok-$slug", 'refresh_token' => "ref-$slug",
                'token_expires_at' => now()->addHours(5), 'active' => true, 'auto_sync_stock' => true, 'conectado_at' => now()->subDay(), 'ordenes_revisadas_at' => now()]);
        }

        return $e;
    }

    private function como(Empresa $e): void
    {
        app()->instance('tenant_id', $e->id);
        $u = User::firstOrCreate(['email' => "u{$e->id}@example.test"], ['name' => 'U', 'password' => 'secret123', 'empresa_id' => $e->id]);
        foreach (['ver mercado libre', 'gestionar mercado libre', 'gestionar productos'] as $p) {
            $u->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        Sanctum::actingAs($u);
    }

    private function publicado(Empresa $e, string $item, int $stock): Producto
    {
        app()->instance('tenant_id', $e->id);
        $p = Producto::create(['nombre' => "P $item", 'precio' => 100, 'precio_compra' => 40, 'stock' => $stock, 'control_stock' => true, 'activo' => true]);
        ProductoMeli::create(['producto_id' => $p->id, 'meli_item_id' => $item, 'status' => 'active', 'price_usd' => 130])->forceFill(['created_at' => now()->subHours(3)])->save();
        app()->forgetInstance('tenant_id');

        return $p;
    }

    private function orden(int $id, int $vendedor, string $item, int $cantidad, string $status = 'paid', array $extra = []): void
    {
        $this->ordenes[$id] = $extra + ['id' => $id, 'status' => $status, 'date_created' => now()->subHour()->toIso8601String(), 'total_amount' => 130 * $cantidad, 'seller' => ['id' => $vendedor],
            'buyer' => ['nickname' => 'COMPRADOR'], 'tags' => [], 'order_items' => [['item' => ['id' => $item, 'title' => 'T'], 'quantity' => $cantidad, 'unit_price' => 130, 'sale_fee' => 19.5]]];
    }

    private function aviso(int $vendedor, string $recurso): void
    {
        $this->postJson('/api/mercado-libre/webhook', ['user_id' => $vendedor, 'resource' => $recurso, 'topic' => 'orders_v2'])->assertOk();
    }

    public function test_cada_venta_se_descuenta_una_vez_en_su_negocio(): void
    {
        $pa = $this->publicado($this->a, 'MLM1', 10);
        $pb = $this->publicado($this->b, 'MLM2', 10);
        $this->orden(9001, 222, 'MLM2', 2);

        $this->aviso(222, '/orders/9001');
        $this->aviso(222, '/orders/9001');
        $this->aviso(222, '/orders/9001');

        $this->assertSame(10, $pa->fresh()->stock);
        $this->assertSame(8, $pb->fresh()->stock);
        $this->assertSame([['MLM2', ['available_quantity' => 8], 'Bearer tok-b']], $this->enviado);
        $orden = MeliOrden::sole();
        $this->assertSame($this->b->id, $orden->empresa_id);
        $this->assertEquals([260, 39], [$orden->total, $orden->comision]);
        $this->assertDatabaseHas('inventario_movimientos', ['producto_id' => $pb->id, 'tipo' => 'mercado_libre', 'cantidad' => -2, 'referencia' => 'ML 9001']);
        $this->assertFalse(app()->bound('tenant_id'), 'El aviso no debe dejar puesto el negocio');

        // Un vendedor que no es de nadie, o una orden de otra cuenta, no hace nada.
        $this->aviso(999, '/orders/9001');
        $this->aviso(111, '/orders/9001');
        $this->assertSame(10, $pa->fresh()->stock);
    }

    public function test_cancelada_regresa_las_piezas_salvo_si_ya_se_entrego(): void
    {
        $p = $this->publicado($this->a, 'MLM1', 5);
        $this->orden(1, 111, 'MLM1', 2);
        $this->orden(2, 111, 'MLM1', 1);
        $this->aviso(111, '/orders/1');
        $this->aviso(111, '/orders/2');
        $this->assertSame(2, $p->fresh()->stock);

        $this->orden(1, 111, 'MLM1', 2, 'cancelled');
        $this->orden(2, 111, 'MLM1', 1, 'cancelled', ['tags' => ['delivered']]);
        foreach ([1, 1, 2] as $id) {
            $this->aviso(111, "/orders/$id");
        }
        $this->assertSame(4, $p->fresh()->stock);
        $this->assertStringContainsString('después de entregarse', MeliOrden::withoutGlobalScopes()->firstWhere('meli_order_id', 2)->aviso);
    }

    public function test_sin_pagar_no_descuenta_y_lo_ligado_despues_de_la_venta_tampoco(): void
    {
        $p = $this->publicado($this->a, 'MLM1', 5);
        $this->orden(1, 111, 'MLM1', 1, 'payment_required');
        $this->aviso(111, '/orders/1');
        $this->assertSame(5, $p->fresh()->stock);
        $this->orden(1, 111, 'MLM1', 1);
        $this->aviso(111, '/orders/1');
        $this->assertSame(4, $p->fresh()->stock);

        $this->orden(2, 111, 'MLM1', 1, 'paid', ['date_created' => now()->subDays(2)->toIso8601String()]);
        $this->orden(3, 111, 'MLM77', 1);
        $this->aviso(111, '/orders/2');
        $this->aviso(111, '/orders/3');
        $this->assertSame(4, $p->fresh()->stock);
        $this->assertNotNull(MeliOrden::withoutGlobalScopes()->firstWhere('meli_order_id', 3)->aviso);
    }

    public function test_kit_descuenta_sus_piezas_y_actualiza_todas_las_publicaciones(): void
    {
        $p = $this->publicado($this->a, 'MLM1', 10);
        app()->instance('tenant_id', $this->a->id);
        $kit = ProductoMeli::create(['meli_item_id' => 'MLM5', 'status' => 'active']);
        $kit->forceFill(['created_at' => now()->subHours(3)])->save();
        ProductoMeliKit::create(['producto_meli_id' => $kit->id, 'producto_id' => $p->id, 'cantidad' => 3]);
        app()->forgetInstance('tenant_id');

        $this->orden(1, 111, 'MLM5', 2);
        $this->aviso(111, '/orders/1');

        $this->assertSame(4, $p->fresh()->stock);
        $this->assertEqualsCanonicalizing([['MLM1', 4], ['MLM5', 1]], array_map(fn ($e) => [$e[0], $e[1]['available_quantity']], $this->enviado));
    }

    public function test_cualquier_cambio_de_existencia_se_manda_sin_tocar_el_precio(): void
    {
        $p = $this->publicado($this->a, 'MLM1', 5);
        $this->como($this->a);
        InventarioService::con(['tipo' => 'cancelacion'], fn () => $p->increment('stock', 2));
        $p->update(['precio' => 80]);
        $this->assertSame([['MLM1', ['available_quantity' => 7], 'Bearer tok-a']], $this->enviado);

        $this->postJson("/api/mercado-libre/productos/{$p->id}/sync-price", ['price' => 145])->assertOk();
        $this->assertEquals(['price' => 145], $this->enviado[1][1]);

        $p->delete();
        $this->assertSame(['available_quantity' => 0], $this->enviado[2][1]);

        MercadoLibreConfig::query()->update(['auto_sync_stock' => false]);
        $q = $this->publicado($this->a, 'MLM3', 5);
        $q->update(['stock' => 1]);
        $this->assertCount(3, $this->enviado);
    }

    public function test_aviso_de_publicacion_no_pisa_la_existencia(): void
    {
        $p = $this->publicado($this->a, 'MLM1', 5);
        Http::fake(['*/items/MLM1' => Http::response(['status' => 'paused', 'available_quantity' => 99, 'price' => 150])]);
        MercadoLibreService::enNegocio(MercadoLibreConfig::deVendedor(111), fn ($ml) => $ml->procesarPublicacion('MLM1'));
        $this->assertSame(5, $p->fresh()->stock);
    }

    public function test_conectar_liga_la_cuenta_al_negocio_que_lo_pidio(): void
    {
        $c = $this->negocio('c', null);
        $this->como($c);
        $url = $this->getJson('/api/mercado-libre/auth-url')->assertOk()->json('auth_url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(['app-1', 'https://api.test/cb'], [$q['client_id'], $q['redirect_uri']]);

        app()->forgetInstance('tenant_id'); // el regreso no trae sesión
        $this->get("/api/mercado-libre/callback?code=x&state={$q['state']}")->assertRedirect('https://web.test/mercadolibre?connected=1');
        $config = MercadoLibreConfig::deVendedor(333);
        $this->assertSame($c->id, $config->empresa_id);
        $this->assertSame('nuevo', $config->access_token);
        $this->assertNotSame('nuevo', DB::table('mercado_libre_config')->where('id', $config->id)->value('access_token'), 'La llave se guarda cifrada');
        $this->assertSame('tok-a', MercadoLibreConfig::deVendedor(111)->access_token);

        // El mismo enlace no sirve dos veces, y la cuenta no se puede conectar en otro negocio.
        $this->assertStringContainsString('error=', $this->get("/api/mercado-libre/callback?code=x&state={$q['state']}")->headers->get('Location'));
        $d = $this->negocio('d', null);
        $this->como($d);
        parse_str(parse_url($this->getJson('/api/mercado-libre/auth-url')->json('auth_url'), PHP_URL_QUERY), $q);
        $this->assertStringContainsString('otro+negocio', $this->get("/api/mercado-libre/callback?code=x&state={$q['state']}")->headers->get('Location'));

        $this->como($c);
        $json = $this->getJson('/api/mercado-libre/config')->assertOk()->assertJsonPath('connected', true)->assertJsonPath('seller_name', 'TIENDA_C')->getContent();
        $this->assertStringNotContainsString('nuevo', $json);
    }

    public function test_renueva_solo_al_vencer_y_desconecta_solo_si_se_revoco(): void
    {
        $config = MercadoLibreConfig::deVendedor(111);
        $this->assertFalse($config->isTokenExpiringSoon());
        $config->update(['token_expires_at' => now()->addMinutes(5)]);
        $this->assertTrue((new MercadoLibreService($config))->refreshToken());
        $this->assertSame('r2', $config->fresh()->refresh_token);

        $config->update(['token_expires_at' => now(), 'refresh_token' => 'revocado']);
        $this->assertFalse((new MercadoLibreService($config))->refreshToken());
        $this->assertFalse($config->fresh()->active);
        $this->assertNotNull($config->fresh()->error);
    }

    public function test_revision_encuentra_ventas_sin_aviso_y_no_las_repite(): void
    {
        $p = $this->publicado($this->a, 'MLM1', 5);
        $this->orden(1, 111, 'MLM1', 1);
        $this->artisan('ml:revisar')->assertSuccessful();
        $this->artisan('ml:revisar')->assertSuccessful();
        $this->aviso(111, '/orders/1');
        $this->assertSame(4, $p->fresh()->stock);

        $this->como($this->a);
        $this->getJson('/api/mercado-libre/ordenes')->assertOk()->assertJsonCount(1, 'data');
        $this->como($this->b);
        $this->getJson('/api/mercado-libre/ordenes')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/mercado-libre/products')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_resumen_descuenta_comision_y_costo(): void
    {
        $this->publicado($this->a, 'MLM1', 5);
        $this->orden(1, 111, 'MLM1', 2);
        $this->orden(2, 111, 'MLM1', 1, 'cancelled');
        $this->orden(3, 111, 'MLM77', 1); // sin ligar: se cuenta como vendida, no en la ganancia
        foreach ([1, 2, 3] as $id) {
            $this->aviso(111, "/orders/$id");
        }
        $this->como($this->a);
        // 260 − 39 de comisión − 80 de costo
        $this->assertEquals(['ventas' => 2, 'vendido' => 390, 'comision' => 58.5, 'ganancia' => 141, 'sin_costo' => 1], $this->getJson('/api/mercado-libre/ordenes')->assertOk()->json('resumen'));
    }

    public function test_importar_no_liga_a_un_producto_solo_parecido(): void
    {
        $this->como($this->a);
        $nuevo = fn (string $nombre, ?string $codigo = null) => Producto::create(['nombre' => $nombre, 'codigo_barras' => $codigo, 'precio' => 50, 'stock' => 7, 'control_stock' => true, 'activo' => true]);
        $parecido = $nuevo('Labial mate rojo 01');
        $codigo = $nuevo('Otro nombre', '0750123');
        $item = fn (string $id, string $titulo, array $extra = []) => $this->items[$id] = $extra + ['id' => $id, 'title' => $titulo, 'price' => 90, 'available_quantity' => 3, 'status' => 'active', 'attributes' => []];
        $item('MLM1', 'Labial mate rojo 02');
        $item('MLM2', 'Rimel', ['attributes' => [['id' => 'GTIN', 'value_name' => '750123']]]);
        $item('MLM3', 'Playera', ['variations' => [['id' => 1]]]);

        $r = $this->postJson('/api/mercado-libre/importar', ['meli_item_ids' => ['MLM1', 'MLM2', 'MLM3']])->assertOk();
        $this->assertSame([$codigo->id], array_column($r->json('importados'), 'producto_id'));
        $this->assertSame(['MLM1', 'MLM3'], array_column($r->json('errores'), 'id'));
        $this->assertSame([['MLM2', ['available_quantity' => 7], 'Bearer tok-a']], $this->enviado);

        $this->postJson('/api/mercado-libre/importar', ['meli_item_ids' => ['MLM1'], 'ligas' => ['MLM1' => null]])->assertOk()->assertJsonPath('importados.0.accion', 'creado');
        $this->assertSame(0, $parecido->mercadoLibre()->count());

        $ajeno = Producto::withoutGlobalScopes()->create(['empresa_id' => $this->b->id, 'nombre' => 'X', 'precio' => 1, 'stock' => 1, 'activo' => true]);
        $this->postJson('/api/mercado-libre/importar', ['meli_item_ids' => ['MLM1'], 'ligas' => ['MLM1' => $ajeno->id]])->assertStatus(422);
    }
}
