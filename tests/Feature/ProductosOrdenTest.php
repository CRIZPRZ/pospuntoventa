<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** GET /api/productos?orden=precio_desc|precio_asc|nombre */
class ProductosOrdenTest extends TestCase
{
    use RefreshDatabase;

    public function test_ordena_por_precio_y_nombre(): void
    {
        $empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't-orden', 'email' => 'orden@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(5)]);
        app()->instance('tenant_id', $empresa->id);
        $user = User::query()->create(['name' => 'A', 'email' => 'a-orden@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        Permission::findOrCreate('ver productos', 'web');
        $user->givePermissionTo('ver productos');
        Sanctum::actingAs($user);

        foreach ([['Brocha', 50], ['Arete', 300], ['Collar', 10]] as [$n, $p]) {
            Producto::query()->create(['nombre' => $n, 'precio' => $p, 'stock' => 1]);
        }
        $nombres = fn (string $orden) => collect($this->getJson("/api/productos?orden={$orden}")->assertOk()->json('data'))->pluck('nombre')->all();

        $this->assertSame(['Arete', 'Brocha', 'Collar'], $nombres('precio_desc'));
        $this->assertSame(['Collar', 'Brocha', 'Arete'], $nombres('precio_asc'));
        $this->assertSame(['Arete', 'Brocha', 'Collar'], $nombres('nombre'));
        $this->assertSame(['Collar', 'Arete', 'Brocha'], $nombres('')); // default: más recientes
    }
}
