<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\InventarioService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Detector de fugas: personal, precios y faltantes de inventario. */
class FugasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private User $ana;
    private User $juan;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Carbon::setTestNow('2026-12-23 18:00:00');
        $this->empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't', 'email' => 't@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => '2027-12-31']);
        app()->instance('tenant_id', $this->empresa->id);
        $this->ana = $this->usuario('Ana');
        $this->juan = $this->usuario('Juan');
        $this->ana->givePermissionTo(Permission::findOrCreate('ver fugas', 'web'), Permission::findOrCreate('cancelar ventas', 'web'));
        Sanctum::actingAs($this->ana);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function usuario(string $nombre): User
    {
        return User::query()->create(['name' => $nombre, 'email' => "{$nombre}@example.test", 'password' => 'secret123', 'empresa_id' => $this->empresa->id]);
    }

    private function producto(string $nombre, float $precio = 40, float $costo = 20, int $stock = 50): Producto
    {
        return Producto::query()->create(['nombre' => $nombre, 'precio' => $precio, 'precio_compra' => $costo, 'stock' => $stock, 'control_stock' => true, 'activo' => true]);
    }

    private function venta(User $user, array $extra = [], array $item = []): Venta
    {
        $v = Venta::query()->create($extra + ['user_id' => $user->id, 'subtotal' => 100, 'total' => 100, 'tipo_pago' => 'efectivo', 'estado' => 'completada']);
        if ($item) {
            $v->items()->create($item + ['nombre_producto' => 'X', 'precio_unitario' => 40, 'costo_unitario' => 20, 'cantidad' => 1, 'subtotal' => 40]);
        }

        return $v;
    }

    private function ventas(User $user, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->venta($user);
        }
    }

    private function cancelada(User $user, int $minutos = 5, array $extra = []): void
    {
        $this->venta($user, $extra + ['estado' => 'cancelada', 'cancelada_por' => $user->id, 'cancelada_at' => now()->addMinutes($minutos)]);
    }

    private function fugas(int $dias = 30): array
    {
        return $this->getJson("/api/fugas?dias={$dias}")->assertOk()->json();
    }

    private function senales(array $data, string $nombre): array
    {
        return collect(collect($data['personas'])->firstWhere('nombre', $nombre)['senales'] ?? [])->keyBy('tipo')->all();
    }

    public function test_pide_permiso(): void
    {
        Sanctum::actingAs($this->juan);
        $this->getJson('/api/fugas')->assertForbidden();
    }

    public function test_cancelaciones_se_comparan_con_el_equipo(): void
    {
        $this->ventas($this->ana, 48);
        $this->cancelada($this->ana);
        $this->cancelada($this->ana);
        $this->ventas($this->juan, 26);
        $this->cancelada($this->juan);
        $this->cancelada($this->juan);
        $this->cancelada($this->juan, 180);
        $this->cancelada($this->juan, 5, ['cancelada_por' => $this->ana->id]);

        $data = $this->fugas();
        $this->assertSame([], $this->senales($data, 'Ana'));
        $s = $this->senales($data, 'Juan')['cancelaciones'];
        $this->assertSame([4, 13.3, 4, 1, 3], [$s['veces'], $s['porcentaje'], $s['equipo'], $s['tarde'], $s['propias']]);
        $this->assertEquals(400, $s['monto']);
        $this->assertEquals(0, $data['perdido']); // una cancelación no es dinero perdido por sí sola
    }

    public function test_si_todos_cancelan_igual_o_hay_pocas_ventas_no_hay_senal(): void
    {
        foreach ([$this->ana, $this->juan] as $u) {
            $this->ventas($u, 27);
            for ($i = 0; $i < 3; $i++) {
                $this->cancelada($u);
            }
        }
        $nueva = $this->usuario('Nueva');
        $this->ventas($nueva, 2);
        for ($i = 0; $i < 3; $i++) {
            $this->cancelada($nueva);
        }
        $this->assertSame([], $this->fugas()['personas']);
    }

    public function test_cancelar_guarda_cuando_y_cuenta_por_esa_fecha(): void
    {
        Carbon::setTestNow('2026-12-01 18:00:00');
        $v = $this->venta($this->juan);
        Carbon::setTestNow('2026-12-23 18:00:00');
        $this->postJson("/api/ventas/{$v->id}/cancelar")->assertOk();
        $this->assertSame('2026-12-23 18:00:00', $v->fresh()->cancelada_at->toDateTimeString());
        for ($i = 0; $i < 2; $i++) {
            $this->cancelada($this->juan, 90);
        }
        // Tres canceladas mucho después de venderse avisan aunque haya pocas ventas.
        $this->assertSame(3, $this->senales($this->fugas(7), 'Juan')['cancelaciones']['tarde']);
    }

    public function test_devoluciones_y_descuentos_a_mano(): void
    {
        $p = $this->producto('Labial');
        $this->ventas($this->ana, 30);
        $this->venta($this->ana, [], ['producto_id' => $p->id, 'descuento' => 500, 'promocion' => '3x2']);
        $this->ventas($this->juan, 27);
        for ($i = 0; $i < 3; $i++) {
            $origen = $this->venta($this->juan, [], ['producto_id' => $p->id, 'descuento' => 60, 'subtotal' => 30]);
            $this->venta($this->juan, ['devolucion_de_id' => $origen->id, 'subtotal' => -50, 'total' => -50]);
        }

        $data = $this->fugas();
        $this->assertSame(['Juan'], array_column($data['personas'], 'nombre'));
        $s = $this->senales($data, 'Juan');
        $this->assertEqualsCanonicalizing(['devoluciones', 'descuentos'], array_keys($s));
        $this->assertEquals([3, 150, 10], [$s['devoluciones']['veces'], $s['devoluciones']['monto'], $s['devoluciones']['porcentaje']]);
        $this->assertEquals([3, 180, 0], [$s['descuentos']['veces'], $s['descuentos']['monto'], $s['descuentos']['equipo']]);
        $this->assertSame(61, $data['ventas']);
    }

    public function test_faltantes_de_caja_repetidos(): void
    {
        $turno = fn (User $u, float $dif, int $hace = 1) => Caja::query()->create(['user_id' => $u->id, 'cerrada_por' => $u->id, 'fondo_inicial' => 0, 'estado' => 'cerrada', 'abierta_at' => now()->subDays($hace), 'cerrada_at' => now()->subDays($hace), 'diferencia' => $dif]);
        $turno($this->juan, -40);
        $turno($this->juan, -35);
        $turno($this->juan, 20);
        $turno($this->juan, -5);       // cambio mal dado
        $turno($this->juan, -900, 60); // fuera del periodo
        $turno($this->ana, -80);       // una sola vez y poco

        $data = $this->fugas();
        $this->assertSame([], $this->senales($data, 'Ana'));
        $s = $this->senales($data, 'Juan')['faltantes'];
        $this->assertEquals([2, 75, 20], [$s['veces'], $s['monto'], $s['sobrante']]);
        $this->assertEquals(75, $data['perdido']);
    }

    public function test_vendido_abajo_del_costo(): void
    {
        $promo = $this->producto('Con promo', 40, 30);
        $barato = $this->producto('Precio bajo', 15, 20);
        $riesgo = $this->producto('Sin vender', 5, 8);
        $this->producto('Sano');
        $v = $this->venta($this->ana, [], ['producto_id' => $promo->id, 'costo_unitario' => 30, 'cantidad' => 3, 'descuento' => 60, 'subtotal' => 60, 'promocion' => '2x1']);
        $this->venta($this->ana, ['devolucion_de_id' => $v->id], ['producto_id' => $promo->id, 'costo_unitario' => 30, 'cantidad' => -1, 'subtotal' => -20]);
        $this->venta($this->ana, [], ['producto_id' => $barato->id, 'precio_unitario' => 15, 'costo_unitario' => 20, 'cantidad' => 2, 'subtotal' => 30]);
        $this->venta($this->ana, ['estado' => 'cancelada', 'cancelada_at' => now()], ['producto_id' => $barato->id, 'costo_unitario' => 20, 'subtotal' => 1]);
        $this->venta($this->ana, [], ['costo_unitario' => 99, 'subtotal' => 1]); // venta libre

        $r = $this->fugas()['bajo_costo'];
        $this->assertEquals(30, $r['total']); // promo 2 × 10 + precio 2 × 5
        $this->assertSame([['Con promo', 2, 'promocion'], ['Precio bajo', 2, 'precio'], ['Sin vender', 0, 'precio']],
            array_map(fn ($p) => [$p['nombre'], $p['piezas'], $p['motivo']], $r['productos']));
    }

    public function test_costo_que_subio_y_el_precio_no(): void
    {
        $sube = $this->producto('Sube');
        $ajustado = $this->producto('Ajustado');
        Carbon::setTestNow('2026-11-01 18:00:00');
        foreach ([$sube, $ajustado] as $p) {
            $this->venta($this->ana, [], ['producto_id' => $p->id]);
        }
        Carbon::setTestNow('2026-12-20 18:00:00');
        $sube->update(['precio_compra' => 25]);
        $ajustado->update(['precio_compra' => 25, 'precio' => 50]);
        $this->venta($this->ana, [], ['producto_id' => $sube->id, 'costo_unitario' => 25, 'cantidad' => 4, 'subtotal' => 160]);
        Carbon::setTestNow('2026-12-23 18:00:00');

        $r = $this->fugas(7)['costo_subio'];
        $this->assertCount(1, $r['productos']);
        $p = $r['productos'][0];
        $this->assertEquals(['Sube', 20, 25, 5, 4, 20, 50], [$p['nombre'], $p['costo_antes'], $p['costo'], $p['menos_por_pieza'], $p['piezas'], $p['al_mes'], $p['sugerido']]);
    }

    public function test_faltantes_de_inventario(): void
    {
        $ajustar = fn (Producto $p, int $cantidad, ?string $motivo) => InventarioService::con(['tipo' => 'ajuste', 'nota' => $motivo], fn () => $p->fresh()->increment('stock', $cantidad));
        $rimel = $this->producto('Rímel');
        $ajustar($rimel, -3, 'Conteo físico');
        $ajustar($rimel, -2, 'Robo o faltante');
        $ajustar($rimel, 1, 'Conteo físico');
        $ajustar($rimel, 10, 'Compra');
        $ajustar($this->producto('Mal capturado'), -20, 'Error de captura');
        $cuadra = $this->producto('Cuadra');
        $ajustar($cuadra, -2, 'Conteo físico');
        $ajustar($cuadra, 2, 'Conteo físico');

        $data = $this->fugas();
        $this->assertCount(1, $data['inventario']['productos']);
        $p = $data['inventario']['productos'][0];
        $this->assertEquals(['Rímel', 4, 2, 80], [$p['nombre'], $p['piezas'], $p['veces'], $p['perdido']]);
        $this->assertSame(['Ana'], $p['quien']);
        $this->assertEquals([80, 1], [$data['perdido'], $data['por_revisar']]);
    }

    public function test_no_mezcla_negocios(): void
    {
        $otra = Empresa::query()->create(['nombre' => 'O', 'slug' => 'o', 'email' => 'o@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => '2027-12-31']);
        Producto::query()->create(['empresa_id' => $otra->id, 'nombre' => 'Ajeno', 'precio' => 1, 'precio_compra' => 9, 'stock' => 5, 'activo' => true]);
        Caja::query()->create(['empresa_id' => $otra->id, 'user_id' => $this->juan->id, 'fondo_inicial' => 0, 'estado' => 'cerrada', 'abierta_at' => now(), 'cerrada_at' => now(), 'diferencia' => -900]);
        $data = $this->fugas();
        $this->assertSame([0, [], []], [$data['por_revisar'], $data['personas'], $data['bajo_costo']['productos']]);
    }
}
