<?php

namespace Tests\Feature;

use App\Models\CampoProducto;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Campos personalizados de producto (Talla, Color…): catálogo por negocio, valores en
 * productos.atributos, alta/edición, importación, filtros y aislamiento entre negocios.
 */
class CamposProductoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda campos', 'slug' => 'tienda-campos', 'email' => 'campos@example.test',
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10),
        ]);
        app()->instance('tenant_id', $this->empresa->id);

        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana-campos@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        foreach (['ver productos', 'gestionar productos'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $this->user->givePermissionTo(['ver productos', 'gestionar productos']);
        Sanctum::actingAs($this->user);
    }

    public function test_crud_de_campos_y_borrar_quita_el_valor_de_los_productos(): void
    {
        $id = $this->postJson('/api/campos-producto', ['nombre' => 'Talla', 'tipo' => 'lista', 'opciones' => ['CH', 'M', 'M', ' G ']])
            ->assertCreated()->assertJsonPath('opciones', ['CH', 'M', 'G'])->json('id');
        $this->postJson('/api/campos-producto', ['nombre' => 'Talla', 'tipo' => 'texto'])->assertUnprocessable();
        $this->putJson("/api/campos-producto/{$id}", ['mostrar_en_tabla' => true])->assertOk()->assertJsonPath('mostrar_en_tabla', true);

        $p = Producto::query()->create(['nombre' => 'Blusa', 'precio' => 10, 'stock' => 0, 'atributos' => [$id => 'M', 999 => 'x']]);
        $this->deleteJson("/api/campos-producto/{$id}")->assertOk();
        $this->assertSame([999 => 'x'], $p->fresh()->atributos);
    }

    public function test_alta_y_edicion_normalizan_por_tipo(): void
    {
        $talla = CampoProducto::create(['nombre' => 'Talla', 'tipo' => 'lista', 'opciones' => ['CH', 'M']]);
        $peso = CampoProducto::create(['nombre' => 'Peso', 'tipo' => 'numero']);
        $color = CampoProducto::create(['nombre' => 'Color', 'tipo' => 'texto']);

        $id = $this->postJson('/api/productos', [
            'nombre' => 'Blusa', 'precio' => 100, 'stock' => 1,
            'atributos' => [$talla->id => 'm', $peso->id => '1,200', $color->id => ' Rojo ', 99999 => 'ignorado'],
        ])->assertCreated()->json('id');

        $attrs = Producto::find($id)->atributos;
        $this->assertSame('M', $attrs[$talla->id]); // respeta la opción existente
        $this->assertEquals(1200, $attrs[$peso->id]);
        $this->assertSame('Rojo', $attrs[$color->id]);
        $this->assertArrayNotHasKey(99999, $attrs);

        // FormData manda JSON en texto; vacío = quitar.
        $this->putJson("/api/productos/{$id}", [
            'nombre' => 'Blusa', 'precio' => 100, 'stock' => 1,
            'atributos' => json_encode([$talla->id => 'XL', $color->id => '']),
        ])->assertOk();
        $attrs = Producto::find($id)->atributos;
        $this->assertSame('XL', $attrs[$talla->id]);
        $this->assertArrayNotHasKey($color->id, $attrs);
        $this->assertContains('XL', $talla->fresh()->opciones); // valor nuevo se agrega a la lista
    }

    public function test_importar_combina_atributos_y_filtrar_por_campo(): void
    {
        $talla = CampoProducto::create(['nombre' => 'Talla', 'tipo' => 'lista']);
        $material = CampoProducto::create(['nombre' => 'Material', 'tipo' => 'texto']);
        Producto::query()->create(['nombre' => 'Blusa', 'precio' => 1, 'stock' => 0, 'codigo_barras' => '111', 'atributos' => [$material->id => 'Algodón']]);

        $this->postJson('/api/productos/importar', ['productos' => [
            ['nombre' => 'Blusa', 'codigo_barras' => '111', 'atributos' => [$talla->id => 'M']],
            ['nombre' => 'Falda', 'codigo_barras' => '222', 'atributos' => [$talla->id => 'CH', $material->id => 'Lino']],
        ]])->assertOk()->assertJsonPath('errores', []);

        $blusa = Producto::where('codigo_barras', '111')->first()->atributos;
        $this->assertSame('Algodón', $blusa[$material->id]); // no se pierde lo que no venía
        $this->assertSame('M', $blusa[$talla->id]);

        $this->getJson("/api/productos?campo_id={$talla->id}&campo_valor=CH")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombre', 'Falda');
        $this->getJson("/api/productos?campo_id={$material->id}&campo_valor=algod")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombre', 'Blusa');
        $this->getJson('/api/productos?q=Lino')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_no_se_ven_ni_usan_campos_de_otro_negocio(): void
    {
        $otra = Empresa::query()->create(['nombre' => 'Otra', 'slug' => 'otra-campos', 'email' => 'otra@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10)]);
        $ajeno = CampoProducto::create(['empresa_id' => $otra->id, 'nombre' => 'Secreto', 'tipo' => 'texto']);

        $this->getJson('/api/campos-producto')->assertOk()->assertJsonCount(0);
        $this->putJson("/api/campos-producto/{$ajeno->id}", ['nombre' => 'X'])->assertNotFound();

        $id = $this->postJson('/api/productos', ['nombre' => 'A', 'precio' => 1, 'stock' => 0, 'atributos' => [$ajeno->id => 'x']])->assertCreated()->json('id');
        $this->assertNull(Producto::find($id)->atributos);
    }

    public function test_sin_permiso_de_productos_no_gestiona_campos(): void
    {
        $cajero = User::query()->create(['name' => 'Beto', 'email' => 'beto-campos@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        $cajero->givePermissionTo('ver productos');
        Sanctum::actingAs($cajero);

        $this->getJson('/api/campos-producto')->assertOk();
        $this->postJson('/api/campos-producto', ['nombre' => 'Talla', 'tipo' => 'texto'])->assertForbidden();
    }
}
