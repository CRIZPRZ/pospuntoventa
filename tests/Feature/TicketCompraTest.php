<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EntradaMercancia;
use App\Models\InventarioMovimiento;
use App\Models\Producto;
use App\Models\ProductoCodigoProveedor;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Surtir desde la foto del ticket: Gemini lee renglones, se emparejan con
 * productos (código, código aprendido, nombre) y al confirmar se crean los
 * nuevos, se aprenden los códigos y queda una sola entrada en el kardex.
 */
class TicketCompraTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;
    private Proveedor $prov;
    private Producto $brillo;
    private Producto $fijador;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['services.gemini.key' => 'test-key', 'services.gemini.model' => 'gemini-test']);

        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda ticket', 'slug' => 'tienda-ticket', 'email' => 'ticket@example.test',
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10),
        ]);
        app()->instance('tenant_id', $this->empresa->id);

        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        foreach (['registrar entradas', 'gestionar productos'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $this->user->givePermissionTo(['registrar entradas', 'gestionar productos']);
        Sanctum::actingAs($this->user);

        $this->prov = Proveedor::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Rubí Cosméticos']);
        // Guardado como EAN-13 con cero a la izquierda; el ticket lo imprime como UPC-12.
        $this->brillo = Producto::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Brillo Italia Thirsty Pout', 'codigo_barras' => '0782353174033', 'precio' => 70, 'precio_compra' => 40, 'stock' => 2, 'control_stock' => true]);
        $this->fijador = Producto::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Fijador Pink Up FX Fixer 140ml', 'precio' => 130, 'precio_compra' => 80, 'stock' => 0, 'control_stock' => true]);
    }

    private function fakeGemini(array $lineas, ?float $total = null, ?float $articulos = null): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode([
                'proveedor' => 'RUBI', 'total' => $total, 'total_articulos' => $articulos, 'lineas' => $lineas,
            ])]]], 'finishReason' => 'STOP']],
        ])]);
    }

    private function leer()
    {
        return $this->post('/api/inventario/ticket/leer', [
            'fotos' => [UploadedFile::fake()->image('ticket.jpg', 800, 1600)],
            'proveedor_id' => $this->prov->id,
        ], ['Accept' => 'application/json']);
    }

    public function test_lee_ticket_y_empareja_por_codigo_nombre_o_nuevo(): void
    {
        $this->fakeGemini([
            ['codigo' => '782353174033', 'descripcion' => 'brillo italia 4.1g.174 thirsty pout a1', 'cantidad' => 6, 'precio_unitario' => 44.5, 'importe' => 267],
            ['codigo' => '05RUBI00000', 'descripcion' => 'fijador pink up fx fixer 140ml', 'cantidad' => 2, 'precio_unitario' => 87.5, 'importe' => 175],
            ['codigo' => 'R1072', 'descripcion' => 'esponja beauty blender rosa', 'cantidad' => 3, 'precio_unitario' => 15, 'importe' => 45],
        ], 487, 11);

        $res = $this->leer()->assertOk()->json();

        $this->assertSame('codigo', $res['lineas'][0]['metodo']);
        $this->assertSame($this->brillo->id, $res['lineas'][0]['producto']['id']);

        $this->assertSame('nombre', $res['lineas'][1]['metodo']);
        $this->assertSame($this->fijador->id, $res['lineas'][1]['sugerencias'][0]['id']);

        $this->assertNull($res['lineas'][2]['metodo']);
        $this->assertNull($res['lineas'][2]['producto']);

        $this->assertTrue($res['cuadre']['cuadra_total']);
        $this->assertTrue($res['cuadre']['cuadra_piezas']);

        Http::assertSent(fn ($r) => $r->hasHeader('x-goog-api-key', 'test-key')
            && !str_contains($r->url(), 'key=')
            && str_contains($r->url(), 'models/gemini-test:generateContent')
            && isset($r['contents'][0]['parts'][0]['inline_data']['data']));
    }

    public function test_confirmar_crea_nuevos_aprende_codigos_y_registra_una_entrada(): void
    {
        $res = $this->postJson('/api/inventario/ticket/confirmar', [
            'proveedor_id' => $this->prov->id,
            'actualizar_costo' => true,
            'lineas' => [
                ['producto_id' => $this->brillo->id, 'cantidad' => 6, 'costo_unitario' => 44.5, 'codigo_ticket' => '782353174033', 'descripcion_ticket' => 'brillo italia'],
                ['producto_id' => $this->fijador->id, 'cantidad' => 2, 'costo_unitario' => 87.5, 'codigo_ticket' => '05RUBI00000', 'descripcion_ticket' => 'fijador pink up'],
                ['nuevo' => ['nombre' => 'Esponja Beauty Blender Rosa', 'precio' => 35, 'codigo_barras' => 'R1072'], 'cantidad' => 3, 'costo_unitario' => 15, 'codigo_ticket' => 'R1072', 'descripcion_ticket' => 'esponja beauty blender rosa'],
            ],
        ])->assertCreated()->json();

        $this->assertSame(1, $res['creados']);
        $this->assertSame(1, EntradaMercancia::count());
        $this->assertSame(11, $res['entrada']['total_piezas']);

        $this->assertSame(8, $this->brillo->fresh()->stock);
        $this->assertSame('44.50', (string) $this->brillo->fresh()->precio_compra); // tal como viene en el ticket
        $this->assertSame(2, $this->fijador->fresh()->stock);

        $nuevo = Producto::where('nombre', 'Esponja Beauty Blender Rosa')->firstOrFail();
        $this->assertSame(3, $nuevo->stock);
        $this->assertSame($this->prov->id, $nuevo->proveedor_id);
        $this->assertSame('15.00', (string) $nuevo->precio_compra);
        $this->assertSame(1, InventarioMovimiento::where('producto_id', $nuevo->id)->where('tipo', 'entrada')->count());

        $this->assertSame($this->fijador->id, ProductoCodigoProveedor::where('clave', '5RUBI00000')->value('producto_id'));

        // El siguiente ticket del mismo proveedor sale emparejado solo.
        $this->fakeGemini([
            ['codigo' => '05RUBI00000', 'descripcion' => 'fijador pink up fx fixer 140 ml', 'cantidad' => 1, 'precio_unitario' => 87.5, 'importe' => 87.5],
            ['codigo' => 'R1072', 'descripcion' => 'esponja rosa', 'cantidad' => 1, 'precio_unitario' => 15, 'importe' => 15],
        ]);
        $l = $this->leer()->assertOk()->json('lineas');
        $this->assertSame('aprendido', $l[0]['metodo']);
        $this->assertSame($this->fijador->id, $l[0]['producto']['id']);
        $this->assertSame('codigo', $l[1]['metodo']); // el nuevo quedó con R1072 como código de barras
        $this->assertSame($nuevo->id, $l[1]['producto']['id']);
    }

    public function test_sin_permiso_de_productos_no_puede_crear_nuevos(): void
    {
        $cajero = User::query()->create(['name' => 'Beto', 'email' => 'beto@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        $cajero->givePermissionTo('registrar entradas');
        Sanctum::actingAs($cajero);

        $this->postJson('/api/inventario/ticket/confirmar', [
            'lineas' => [['nuevo' => ['nombre' => 'X', 'precio' => 10], 'cantidad' => 1]],
        ])->assertForbidden();
        $this->assertSame(0, EntradaMercancia::count());

        $this->postJson('/api/inventario/ticket/confirmar', [
            'lineas' => [['producto_id' => $this->brillo->id, 'cantidad' => 1]],
        ])->assertCreated();
    }

    public function test_no_acepta_productos_de_otra_empresa(): void
    {
        $otra = Empresa::query()->create(['nombre' => 'Otra', 'slug' => 'otra', 'email' => 'o@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDay()]);
        $ajeno = Producto::withoutGlobalScopes()->create(['empresa_id' => $otra->id, 'nombre' => 'Ajeno', 'precio' => 1, 'stock' => 0]);

        $this->postJson('/api/inventario/ticket/confirmar', ['lineas' => [['producto_id' => $ajeno->id, 'cantidad' => 5]]])
            ->assertStatus(422);
        $this->assertSame(0, (int) Producto::withoutGlobalScopes()->find($ajeno->id)->stock);
    }

    public function test_errores_de_gemini_dan_mensaje_claro(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['code' => 429]], 429)]);
        $this->leer()->assertStatus(422)->assertJson(['message' => 'Se alcanzó el límite de lecturas por ahora. Espera un minuto e intenta de nuevo.']);

        config(['services.gemini.key' => null]);
        $this->leer()->assertStatus(422)->assertJsonPath('message', 'La lectura de tickets no está configurada. Contacta a soporte.');
    }

    public function test_si_el_modelo_no_acepta_el_nivel_de_pensamiento_reintenta_sin_el(): void
    {
        config(['services.gemini.thinking' => 'minimal']);
        Http::fakeSequence('generativelanguage.googleapis.com/*')
            ->push(['error' => ['code' => 400, 'message' => 'Thinking level MINIMAL is not supported for this model.']], 400)
            ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['lineas' => [
                ['codigo' => '782353174033', 'descripcion' => 'brillo', 'cantidad' => 1, 'precio_unitario' => 44.5, 'importe' => 44.5],
            ]])]]]]]]);

        $this->leer()->assertOk()->assertJsonPath('lineas.0.producto.id', $this->brillo->id);

        $enviados = Http::recorded();
        $this->assertSame('minimal', $enviados[0][0]['generationConfig']['thinkingConfig']['thinkingLevel']);
        $this->assertArrayNotHasKey('thinkingConfig', $enviados[1][0]['generationConfig']);
    }

    public function test_proveedor_y_categoria_por_renglon_sobrescriben_los_generales(): void
    {
        $otro = Proveedor::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Pink Up']);
        $cat = \App\Models\Categoria::query()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Maquillaje']);

        $this->postJson('/api/inventario/ticket/confirmar', [
            'proveedor_id' => $this->prov->id,
            'categoria_id' => $cat->id,
            'lineas' => [
                ['nuevo' => ['nombre' => 'Hereda', 'precio' => 10], 'cantidad' => 1],
                ['nuevo' => ['nombre' => 'Otro proveedor', 'precio' => 10, 'proveedor_id' => $otro->id], 'cantidad' => 1],
                ['nuevo' => ['nombre' => 'Sin nada', 'precio' => 10, 'proveedor_id' => null, 'categoria_id' => null], 'cantidad' => 1],
            ],
        ])->assertCreated();

        $p = fn ($n) => Producto::where('nombre', $n)->firstOrFail();
        $this->assertSame([$this->prov->id, $cat->id], [$p('Hereda')->proveedor_id, $p('Hereda')->categoria_id]);
        $this->assertSame([$otro->id, $cat->id], [$p('Otro proveedor')->proveedor_id, $p('Otro proveedor')->categoria_id]);
        $this->assertSame([null, null], [$p('Sin nada')->proveedor_id, $p('Sin nada')->categoria_id]);
    }

    public function test_puede_cambiar_precio_de_venta_de_productos_existentes(): void
    {
        $this->postJson('/api/inventario/ticket/confirmar', ['lineas' => [
            ['producto_id' => $this->brillo->id, 'cantidad' => 1, 'costo_unitario' => 50, 'precio_venta' => 100],
            ['producto_id' => $this->fijador->id, 'cantidad' => 1],
        ]])->assertCreated();

        $this->assertSame('100.00', (string) $this->brillo->fresh()->precio);
        $this->assertSame('130.00', (string) $this->fijador->fresh()->precio); // sin precio_venta: no se toca

        $cajero = User::query()->create(['name' => 'Beto', 'email' => 'beto2@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        $cajero->givePermissionTo('registrar entradas');
        Sanctum::actingAs($cajero);
        $this->postJson('/api/inventario/ticket/confirmar', ['lineas' => [
            ['producto_id' => $this->brillo->id, 'cantidad' => 1, 'precio_venta' => 1],
        ]])->assertForbidden();
        $this->assertSame('100.00', (string) $this->brillo->fresh()->precio);
    }

    public function test_puede_cambiar_categoria_y_marca_de_productos_existentes(): void
    {
        $cat = \App\Models\Categoria::query()->create(['nombre' => 'Maquillaje', 'activo' => true]);
        $marca = \App\Models\Marca::query()->create(['nombre' => 'Pink Up', 'activo' => true]);
        $this->brillo->update(['marca_id' => $marca->id]);

        $this->postJson('/api/inventario/ticket/confirmar', ['lineas' => [
            ['producto_id' => $this->brillo->id, 'cantidad' => 1, 'categoria_id' => $cat->id, 'marca_id' => null],
            ['producto_id' => $this->fijador->id, 'cantidad' => 1, 'marca_id' => $marca->id],
        ]])->assertCreated();

        $brillo = $this->brillo->fresh();
        $this->assertSame($cat->id, $brillo->categoria_id);
        $this->assertNull($brillo->marca_id); // null = quitar
        $this->assertSame($marca->id, $this->fijador->fresh()->marca_id);

        $cajero = User::query()->create(['name' => 'Beto', 'email' => 'beto3@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        $cajero->givePermissionTo('registrar entradas');
        Sanctum::actingAs($cajero);
        $this->postJson('/api/inventario/ticket/confirmar', ['lineas' => [
            ['producto_id' => $this->brillo->id, 'cantidad' => 1, 'marca_id' => $marca->id],
        ]])->assertForbidden();
    }
}
