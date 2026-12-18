<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Marcas: catálogo igual que categorías y presente en todo lo que crea o filtra
 * productos (alta, importación, filtros, kardex, reportes, ticket por foto).
 */
class MarcasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda marcas', 'slug' => 'tienda-marcas', 'email' => 'marcas@example.test',
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10),
        ]);
        app()->instance('tenant_id', $this->empresa->id);

        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        $perms = ['ver marcas', 'gestionar marcas', 'ver productos', 'gestionar productos', 'ver inventario', 'ver reportes', 'registrar entradas'];
        foreach ($perms as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $this->user->givePermissionTo($perms);
        Sanctum::actingAs($this->user);
    }

    public function test_crud_de_marcas(): void
    {
        $id = $this->postJson('/api/marcas', ['nombre' => 'Pink Up', 'color' => '#ec4899'])->assertCreated()->json('id');
        $this->getJson('/api/marcas')->assertOk()->assertJsonPath('0.nombre', 'Pink Up');
        $this->putJson("/api/marcas/{$id}", ['nombre' => 'Pink Up Cosmetics'])->assertOk()->assertJsonPath('nombre', 'Pink Up Cosmetics');

        $p = Producto::query()->create(['nombre' => 'Fijador', 'precio' => 10, 'stock' => 0, 'marca_id' => $id]);
        $this->deleteJson("/api/marcas/{$id}")->assertOk();
        $this->assertNull($p->fresh()->marca_id); // el producto se queda sin marca, no se borra
    }

    public function test_sin_permiso_no_gestiona_marcas(): void
    {
        $otro = User::query()->create(['name' => 'Beto', 'email' => 'beto@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        $otro->givePermissionTo('ver marcas');
        Sanctum::actingAs($otro);
        $this->getJson('/api/marcas')->assertOk();
        $this->postJson('/api/marcas', ['nombre' => 'X'])->assertForbidden();
    }

    public function test_producto_con_marca_por_nombre_la_crea_y_se_puede_filtrar_y_buscar(): void
    {
        $res = $this->postJson('/api/productos', ['nombre' => 'Rubor', 'precio' => 40, 'stock' => 1, 'marca' => 'Bissu'])->assertCreated();
        $res->assertJsonPath('marca.nombre', 'Bissu');
        $marcaId = $res->json('marca_id');
        Producto::query()->create(['nombre' => 'Otro', 'precio' => 1, 'stock' => 0]);

        $this->getJson("/api/productos?marca_id={$marcaId}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/productos?marca=Bissu')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/productos?q=biss')->assertOk()->assertJsonCount(1, 'data');

        // Misma marca por nombre: no se duplica.
        $this->postJson('/api/productos', ['nombre' => 'Sombra', 'precio' => 40, 'stock' => 1, 'marca' => 'Bissu'])->assertCreated();
        $this->assertSame(1, Marca::count());
    }

    public function test_no_acepta_marca_de_otra_empresa(): void
    {
        $otra = Empresa::query()->create(['nombre' => 'Otra', 'slug' => 'otra', 'email' => 'o@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDay()]);
        $ajena = Marca::withoutGlobalScopes()->create(['empresa_id' => $otra->id, 'nombre' => 'Ajena']);
        $this->postJson('/api/productos', ['nombre' => 'X', 'precio' => 1, 'stock' => 0, 'marca_id' => $ajena->id])->assertStatus(422);
    }

    public function test_importacion_con_marca_no_borra_la_existente_si_no_viene(): void
    {
        $this->postJson('/api/productos/importar', ['productos' => [
            ['nombre' => 'Rimel', 'codigo_barras' => '111', 'marca' => '4 en 1'],
        ]])->assertOk();
        $p = Producto::where('codigo_barras', '111')->firstOrFail();
        $this->assertSame('4 en 1', $p->marca->nombre);

        $this->postJson('/api/productos/importar', ['productos' => [['nombre' => 'Rimel', 'codigo_barras' => '111', 'precio' => 30]]])->assertOk();
        $this->assertSame('4 en 1', $p->fresh()->marca->nombre);
    }

    public function test_kardex_y_reportes_filtran_por_marca(): void
    {
        $marca = Marca::query()->create(['nombre' => 'Italia']);
        $a = Producto::query()->create(['nombre' => 'Labial Italia', 'precio' => 50, 'stock' => 5, 'marca_id' => $marca->id]);
        Producto::query()->create(['nombre' => 'Sin marca', 'precio' => 10, 'stock' => 3]);

        $movs = $this->getJson("/api/inventario/movimientos?marca_id={$marca->id}")->assertOk()->json('data');
        $this->assertCount(1, $movs);
        $this->assertSame($a->id, $movs[0]['producto_id']);

        $top = $this->getJson("/api/reportes/productos-top?marca_id={$marca->id}")->assertOk()->json();
        $this->assertSame([$a->id], array_column($top, 'producto_id'));
        $this->getJson('/api/reportes/marcas')->assertOk();
    }

    public function test_ticket_lee_marca_y_crea_la_que_no_existe(): void
    {
        config(['services.gemini.key' => 'k', 'services.gemini.model' => 'm', 'services.gemini.thinking' => null]);
        $bissu = Marca::query()->create(['nombre' => 'Bissu']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['lineas' => [
            ['codigo' => 'A1', 'descripcion' => 'rubor bissu', 'marca' => 'bissu', 'cantidad' => 1, 'precio_unitario' => 40, 'importe' => 40],
            ['codigo' => 'B2', 'descripcion' => 'fijador pink up', 'marca' => 'Pink Up', 'cantidad' => 1, 'precio_unitario' => 80, 'importe' => 80],
        ]])]]]]]])]);

        $l = $this->post('/api/inventario/ticket/leer', ['fotos' => [UploadedFile::fake()->image('t.jpg')]], ['Accept' => 'application/json'])->assertOk()->json('lineas');
        $this->assertSame(['id' => $bissu->id, 'nombre' => 'Bissu'], $l[0]['marca']);
        $this->assertSame(['id' => null, 'nombre' => 'Pink Up'], $l[1]['marca']);

        $this->postJson('/api/inventario/ticket/confirmar', ['lineas' => [
            ['nuevo' => ['nombre' => 'Rubor Bissu', 'precio' => 80, 'marca_id' => $bissu->id], 'cantidad' => 1],
            ['nuevo' => ['nombre' => 'Fijador Pink Up', 'precio' => 160, 'marca' => 'Pink Up'], 'cantidad' => 1],
        ]])->assertCreated();

        $this->assertSame('Bissu', Producto::where('nombre', 'Rubor Bissu')->first()->marca->nombre);
        $this->assertSame('Pink Up', Producto::where('nombre', 'Fijador Pink Up')->first()->marca->nombre);
        $this->assertSame(2, Marca::count());
    }
}
