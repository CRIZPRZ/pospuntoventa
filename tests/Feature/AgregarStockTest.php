<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * POST /api/productos/{id}/agregar-stock — usado por el POS cuando un producto
 * se quedó sin existencias al momento de vender. Suma (no reemplaza) y exige
 * permiso de gestionar productos.
 */
class AgregarStockTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->empresa = Empresa::query()->create([
            'nombre' => 'Tienda stock', 'slug' => 'tienda-stock', 'email' => 'stock@example.test',
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10),
        ]);
        app()->instance('tenant_id', $this->empresa->id);

        $this->producto = Producto::query()->create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Labial',
            'precio' => 40, 'stock' => 0, 'control_stock' => true,
        ]);
    }

    private function usuario(bool $puedeGestionar): User
    {
        $user = User::query()->create([
            'name' => 'Usuario', 'email' => uniqid().'@example.test',
            'password' => 'secret123', 'empresa_id' => $this->empresa->id,
        ]);
        if ($puedeGestionar) {
            Permission::findOrCreate('gestionar productos', 'web');
            $user->givePermissionTo('gestionar productos');
        }
        return $user;
    }

    public function test_suma_existencias_sin_reemplazar(): void
    {
        Sanctum::actingAs($this->usuario(true));

        $this->postJson("/api/productos/{$this->producto->id}/agregar-stock", ['cantidad' => 5])
            ->assertOk()->assertJsonPath('stock', 5);
        $this->postJson("/api/productos/{$this->producto->id}/agregar-stock", ['cantidad' => 3])
            ->assertOk()->assertJsonPath('stock', 8);

        $this->assertSame(8, (int) $this->producto->fresh()->stock);
    }

    public function test_rechaza_cantidad_invalida(): void
    {
        Sanctum::actingAs($this->usuario(true));

        $this->postJson("/api/productos/{$this->producto->id}/agregar-stock", ['cantidad' => 0])
            ->assertStatus(422);
        $this->assertSame(0, (int) $this->producto->fresh()->stock);
    }

    public function test_sin_permiso_no_puede_agregar(): void
    {
        Sanctum::actingAs($this->usuario(false));

        $this->postJson("/api/productos/{$this->producto->id}/agregar-stock", ['cantidad' => 5])
            ->assertForbidden();
        $this->assertSame(0, (int) $this->producto->fresh()->stock);
    }
}
