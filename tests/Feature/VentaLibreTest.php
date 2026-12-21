<?php

namespace Tests\Feature;

use App\Events\VentaCompletada;
use App\Http\Controllers\Api\CortesController;
use App\Http\Controllers\Api\VentaController;
use App\Models\Caja;
use App\Models\Empresa;
use App\Models\InventarioMovimiento;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** Venta libre: renglón sin producto del catálogo, no toca inventario. */
class VentaLibreTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([VentaCompletada::class]);
        $empresa = Empresa::query()->create(['nombre' => 'Libre', 'slug' => 'libre', 'email' => 'libre@example.test']);
        app()->instance('tenant_id', $empresa->id);
        $this->user = User::query()->create(['name' => 'Caja', 'email' => 'caja-libre@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        Caja::query()->create(['empresa_id' => $empresa->id, 'user_id' => $this->user->id, 'fondo_inicial' => 0, 'estado' => 'abierta', 'abierta_at' => now()]);
        $this->producto = Producto::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Blusa', 'precio' => 100, 'precio_compra' => 40, 'stock' => 5, 'control_stock' => true]);
    }

    private function vender(array $items)
    {
        $request = Request::create('/api/ventas', 'POST', ['tipo_pago' => 'efectivo', 'items' => $items]);
        $request->setUserResolver(fn () => $this->user);

        return app(VentaController::class)->store($request);
    }

    public function test_venta_libre_junto_a_producto_no_mueve_inventario(): void
    {
        $productos = Producto::count();
        $res = $this->vender([
            ['producto_id' => $this->producto->id, 'cantidad' => 1],
            ['nombre' => 'Arreglo de ropa', 'precio_unitario' => 80, 'costo_unitario' => 30, 'cantidad' => 2],
        ]);
        $this->assertSame(201, $res->getStatusCode(), $res->getContent());

        $venta = Venta::with('items')->firstOrFail();
        $this->assertEquals(260, $venta->total);
        $libre = $venta->items->firstWhere('producto_id', null);
        $this->assertSame('Arreglo de ropa', $libre->nombre_producto);
        $this->assertEquals(30, $libre->costo_unitario);
        $this->assertEquals(160, $libre->subtotal);

        $this->assertSame($productos, Producto::count());           // no crea producto
        $this->assertSame(4, $this->producto->fresh()->stock);      // solo el del catálogo
        $this->assertSame(1, InventarioMovimiento::where('tipo', 'venta')->count());

        // El corte la incluye en "SIN PROVEEDOR"
        $corte = app(CortesController::class)->hoy(Request::create('/x', 'GET'))->getData(true);
        $this->assertEquals(260, collect($corte['ventas_departamento'] ?? [])->sum('monto'));
    }

    public function test_cancelar_venta_libre_y_validacion(): void
    {
        $this->assertSame(201, $this->vender([['nombre' => 'Servicio', 'precio_unitario' => 50, 'cantidad' => 1]])->getStatusCode());
        $venta = Venta::firstOrFail();
        $req = Request::create("/api/ventas/{$venta->id}/cancelar", 'POST', ['motivo' => 'Error']);
        $req->setUserResolver(fn () => $this->user);
        $this->assertSame(200, app(VentaController::class)->cancelar($venta, $req)->getStatusCode());
        $this->assertSame('cancelada', $venta->fresh()->estado);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->vender([['nombre' => 'Sin precio', 'cantidad' => 1]]);
    }
}
