<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Un producto con varios proveedores: uno principal y cada uno con su último costo. */
class ProveedoresMultiplesTest extends TestCase
{
    use RefreshDatabase;

    private Proveedor $a;
    private Proveedor $b;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $empresa = Empresa::query()->create([
            'nombre' => 'T', 'slug' => 't-prov', 'email' => 'prov@example.test',
            'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(10),
        ]);
        app()->instance('tenant_id', $empresa->id);
        $user = User::query()->create(['name' => 'Ana', 'email' => 'ana-p@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        $perms = ['ver productos', 'gestionar productos', 'ver inventario', 'registrar entradas', 'ver proveedores', 'gestionar proveedores'];
        foreach ($perms as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $user->givePermissionTo($perms);
        Sanctum::actingAs($user);

        $this->a = Proveedor::create(['nombre' => 'A']);
        $this->b = Proveedor::create(['nombre' => 'B']);
    }

    /** [nombre => último costo] */
    private function costos(Producto|int $p): array
    {
        return Producto::findOrFail($p instanceof Producto ? $p->id : $p)->proveedores()->orderBy('nombre')->get()
            ->mapWithKeys(fn ($x) => [$x->nombre => $x->pivot->ultimo_costo === null ? null : (float) $x->pivot->ultimo_costo])->all();
    }

    private function base(array $extra = []): array
    {
        return $extra + ['nombre' => 'Rubor', 'precio' => 60, 'precio_compra' => 32, 'stock' => 1];
    }

    public function test_formulario_guarda_varios_filtra_por_cualquiera_y_quita(): void
    {
        $id = $this->postJson('/api/productos', $this->base([
            'proveedor_id' => $this->a->id,
            'proveedores'  => [['id' => $this->a->id, 'costo' => 32], ['id' => $this->b->id, 'costo' => 29]],
        ]))->assertCreated()->assertJsonCount(2, 'proveedores')->json('id');
        $this->assertSame(['A' => 32.0, 'B' => 29.0], $this->costos($id));

        foreach ([$this->a, $this->b] as $p) {
            $this->getJson("/api/productos?proveedor_id={$p->id}")->assertOk()->assertJsonPath('total', 1);
            $this->deleteJson("/api/proveedores/{$p->id}")->assertStatus(422); // tiene productos, aunque sea adicional
        }

        // JSON en texto (FormData) y cambio de principal.
        $this->putJson("/api/productos/{$id}", $this->base([
            'proveedor_id' => $this->b->id,
            'proveedores'  => json_encode([['id' => $this->b->id, 'costo' => 29]]),
        ]))->assertOk()->assertJsonPath('proveedor.nombre', 'B')->assertJsonCount(1, 'proveedores');
        $this->assertSame(['B' => 32.0], $this->costos($id)); // uno solo: su costo es el precio de compra

        $this->putJson("/api/productos/{$id}", $this->base(['proveedor_id' => null, 'proveedores' => []]))->assertOk()->assertJsonPath('proveedor_id', null);
        $this->assertSame([], $this->costos($id));
    }

    public function test_cliente_anterior_que_solo_manda_proveedor_id(): void
    {
        $p = Producto::create($this->base(['proveedor_id' => $this->a->id]));
        $this->assertSame(['A' => 32.0], $this->costos($p));

        $this->putJson("/api/productos/{$p->id}", $this->base(['proveedor_id' => $this->b->id]))->assertOk();
        $this->assertSame(['B' => 32.0], $this->costos($p));

        // Con varios, editar otra cosa no toca la lista.
        $p->ligarProveedor($this->a->id, 30);
        $this->putJson("/api/productos/{$p->id}", $this->base(['proveedor_id' => $this->b->id, 'nombre' => 'Otro']))->assertOk();
        $this->assertSame(['A' => 30.0, 'B' => 32.0], $this->costos($p));

        // Quitar el principal deja al otro en su lugar.
        $this->putJson("/api/productos/{$p->id}", $this->base(['proveedor_id' => null]))->assertOk()->assertJsonPath('proveedor.nombre', 'A');
    }

    public function test_no_acepta_proveedor_de_otro_negocio(): void
    {
        $otra = Empresa::query()->create(['nombre' => 'O', 'slug' => 'o-prov', 'email' => 'o@example.test']);
        $ajeno = Proveedor::withoutGlobalScopes()->create(['nombre' => 'Ajeno', 'empresa_id' => $otra->id]);

        $this->postJson('/api/productos', $this->base(['proveedor_id' => $ajeno->id]))->assertStatus(422);
        $this->postJson('/api/productos', $this->base(['proveedores' => [['id' => $ajeno->id]]]))->assertStatus(422);
    }

    public function test_surtir_con_otro_proveedor_lo_agrega_con_su_costo(): void
    {
        $p = Producto::create($this->base(['proveedor_id' => $this->a->id]));
        $sin = Producto::create($this->base(['nombre' => 'Sin proveedor']));

        $this->postJson('/api/inventario/entradas', [
            'proveedor_id' => $this->b->id, 'actualizar_costo' => true,
            'items' => [['producto_id' => $p->id, 'cantidad' => 2, 'costo_unitario' => 29], ['producto_id' => $sin->id, 'cantidad' => 1]],
        ])->assertCreated();

        $this->assertSame(['A' => 32.0, 'B' => 29.0], $this->costos($p)); // el costo de A no se pisa
        $this->assertSame($this->a->id, $p->fresh()->proveedor_id);      // el principal no cambia
        $this->assertSame($this->b->id, $sin->fresh()->proveedor_id);    // no tenía: queda como principal

        // Sin capturar costo se usa el último de ese proveedor.
        $this->postJson('/api/inventario/entradas', ['proveedor_id' => $this->a->id, 'items' => [['producto_id' => $p->id, 'cantidad' => 1]]])
            ->assertCreated()->assertJsonPath('total_costo', fn ($v) => (float) $v === 32.0);
    }

    public function test_ticket_agrega_proveedor_salvo_que_el_renglon_diga_otra_cosa(): void
    {
        $p = Producto::create($this->base(['proveedor_id' => $this->a->id]));
        $this->postJson('/api/inventario/ticket/confirmar', ['proveedor_id' => $this->b->id, 'lineas' => [
            ['producto_id' => $p->id, 'cantidad' => 1, 'costo_unitario' => 28],
            ['nuevo' => ['nombre' => 'N1', 'precio' => 10], 'cantidad' => 1, 'costo_unitario' => 5],
            ['nuevo' => ['nombre' => 'N2', 'precio' => 10, 'proveedor_id' => null], 'cantidad' => 1, 'costo_unitario' => 5],
        ]])->assertCreated();

        $this->assertSame(['A' => 32.0, 'B' => 28.0], $this->costos($p));
        $this->assertSame(['B' => 5.0], $this->costos(Producto::firstWhere('nombre', 'N1')));
        $this->assertSame([], $this->costos(Producto::firstWhere('nombre', 'N2')));
    }

    public function test_importar_agrega_varios_y_no_borra_si_el_archivo_no_los_trae(): void
    {
        $fila = ['nombre' => 'Rubor', 'codigo_barras' => '750', 'precio' => 60, 'precio_compra' => 32];
        $this->postJson('/api/productos/importar', ['productos' => [$fila + ['categoria' => 'Maquillaje', 'proveedor' => 'A', 'otros_proveedores' => 'B; Nuevo ']]])->assertOk()->assertJsonPath('errores', []);
        $p = Producto::firstWhere('codigo_barras', '750');
        $this->assertSame(['A' => 32.0, 'B' => null, 'Nuevo' => null], $this->costos($p));

        $this->postJson('/api/productos/importar', ['productos' => [$fila]])->assertOk()->assertJsonPath('actualizados', 1);
        $this->assertCount(3, $this->costos($p));
        $this->assertSame('Maquillaje', $p->fresh()->categoria?->nombre);
        $this->assertSame($this->a->id, $p->fresh()->proveedor_id);
    }
}
