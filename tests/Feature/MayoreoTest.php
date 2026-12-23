<?php

namespace Tests\Feature;

use App\Models\Configuracion;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\ProductoCambio;
use App\Models\User;
use App\Services\ImportacionProductosService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Precio de mayoreo por cantidad: opcional, por producto o con un mínimo general del negocio. */
class MayoreoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::query()->create(['nombre' => 'May', 'slug' => 'may', 'email' => 'may@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
        app()->instance('tenant_id', $this->empresa->id);
        $user = User::query()->create(['name' => 'Caja', 'email' => 'may-caja@example.test', 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
        // Sin permiso de configuración, como un cajero: el mínimo debe llegarle en el producto.
        foreach (['ver productos', 'gestionar productos'] as $p) {
            Permission::findOrCreate($p, 'web');
            $user->givePermissionTo($p);
        }
        Sanctum::actingAs($user);
    }

    private function producto(array $datos = []): Producto
    {
        return Producto::query()->create($datos + ['empresa_id' => $this->empresa->id, 'nombre' => 'Blusa', 'precio' => 100, 'precio_mayoreo' => 80, 'stock' => 20]);
    }

    private function general(?int $desde): void
    {
        Configuracion::updateOrCreate(['empresa_id' => $this->empresa->id], ['config' => ['inventario' => ['mayoreo_desde' => $desde]]]);
        Cache::forget('ventas_configuracion_' . $this->empresa->id);
    }

    private function minimo(): ?int
    {
        return $this->getJson('/api/productos')->assertOk()->json('data.0.mayoreo_minimo');
    }

    public function test_sin_minimo_no_hay_mayoreo_y_el_del_producto_manda_sobre_el_general(): void
    {
        $p = $this->producto();
        $this->assertNull($this->minimo()); // negocio que no lo usa
        $this->general(12);
        $this->assertSame(12, $this->minimo());
        $p->update(['mayoreo_desde' => 6]);
        $this->assertSame(6, $this->minimo());
        $this->postJson("/api/productos/{$p->id}/agregar-stock", ['cantidad' => 1])->assertOk()->assertJsonPath('mayoreo_minimo', 6);
    }

    public function test_no_aplica_si_el_precio_falta_o_no_es_menor(): void
    {
        $this->general(6);
        $p = $this->producto(['precio_mayoreo' => null]);
        $this->assertNull($this->minimo());
        $p->update(['precio_mayoreo' => 100]);
        $this->assertNull($this->minimo());
    }

    public function test_guardar_validar_historial_e_importar(): void
    {
        $p = $this->producto();
        $base = ['nombre' => 'Blusa', 'precio' => 100, 'precio_mayoreo' => 80];
        $this->putJson("/api/productos/{$p->id}", $base + ['mayoreo_desde' => 1])->assertStatus(422);
        $this->putJson("/api/productos/{$p->id}", $base + ['mayoreo_desde' => 6])->assertOk();
        $this->assertSame('Mayoreo desde', ProductoCambio::latest('id')->first()->cambios[0]['campo']);

        $previa = (new ImportacionProductosService(null))->previa([['fila' => 2, 'nombre' => 'Blusa', 'mayoreo_desde' => 10]]);
        $this->assertStringContainsString('mayoreo_desde', json_encode($previa));
        $this->postJson('/api/productos/importar', ['productos' => [['fila' => 2, 'nombre' => 'Blusa', 'mayoreo_desde' => 10]]])->assertSuccessful();
        $this->assertSame(10, $p->fresh()->mayoreo_desde);
    }
}
