<?php

namespace Tests\Feature;

use App\Mail\RevisionCuentasMail;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\RevisionCuentasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RevisionCuentasTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Caja $caja;
    private Cliente $cliente;
    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $empresa = Empresa::query()->create(['nombre' => 'Blushing', 'slug' => 'b', 'email' => 'b@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addMonth()]);
        app()->instance('tenant_id', $empresa->id);
        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        foreach (['realizar ventas', 'cancelar ventas'] as $p) {
            $this->user->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        Sanctum::actingAs($this->user);
        $this->caja = Caja::query()->create(['user_id' => $this->user->id, 'fondo_inicial' => 0, 'estado' => 'abierta', 'abierta_at' => now()]);
        $this->cliente = Cliente::query()->create(['nombre' => 'Luis', 'limite_credito' => 5000]);
        $this->producto = Producto::query()->create(['nombre' => 'Labial', 'precio' => 100, 'precio_compra' => 40, 'stock' => 10, 'control_stock' => true]);
    }

    private function vender(string $tipo): Venta
    {
        $r = $this->postJson('/api/ventas', ['tipo_pago' => $tipo, 'cliente_id' => $this->cliente->id, 'items' => [['producto_id' => $this->producto->id, 'cantidad' => 2]]])->assertCreated();

        return Venta::findOrFail($r->json('id'));
    }

    private function hallazgos(): array
    {
        return app(RevisionCuentasService::class)->revisar()->map(fn ($h) => [$h['tipo'], $h['titulo'], $h['detalle']])->all();
    }

    public function test_encuentra_cada_diferencia(): void
    {
        $this->vender('credito');
        $efectivo = $this->vender('efectivo');
        $cancelada = $this->vender('efectivo');
        $this->postJson("/api/ventas/{$cancelada->id}/cancelar")->assertOk();
        $this->assertSame([], $this->hallazgos());

        $this->cuentasCuadran = false;
        $probar = function (string $tabla, int $id, array $mal, array $esperado) {
            $bien = (array) DB::table($tabla)->where('id', $id)->first(array_keys($mal));
            DB::table($tabla)->where('id', $id)->update($mal);
            $this->assertSame([$esperado], $this->hallazgos());
            DB::table($tabla)->where('id', $id)->update($bien);
        };
        $probar('clientes', $this->cliente->id, ['saldo_credito' => 350], ['deudas', 'Deuda de Luis', 'Dice $350.00 y debería ser $200.00']);
        $probar('ventas', $efectivo->id, ['total' => 180], ['pagos', "Venta {$efectivo->folio}", 'Total $180.00, pero sus pagos suman $200.00']);
        $probar('productos', $this->producto->id, ['stock' => 9], ['existencias', 'Existencia de Labial', 'Dice 9 y su historial suma 6']);
        $probar('ventas', $cancelada->id, ['cfdi_uuid' => 'U', 'cfdi_status' => 'timbrado'], ['facturas', "Factura de {$cancelada->folio}", 'La venta de $200.00 está cancelada, pero su factura sigue vigente']);
        $turno = "Turno {$this->caja->id} abierto el " . now()->toDateString();
        $probar('cajas', $this->caja->id, ['total_efectivo' => 400], ['cajas', $turno, 'efectivo: dice $400.00 y sus ventas suman $200.00']);

        $regreso = DB::table('inventario_movimientos')->where('venta_id', $cancelada->id)->where('tipo', 'cancelacion')->value('id');
        DB::table('inventario_movimientos')->where('id', $regreso)->delete();
        $this->assertContains(['canceladas', "Venta cancelada {$cancelada->folio}", 'Labial: el inventario quedó con -2 piezas de diferencia'], $this->hallazgos());
    }

    public function test_avisa_solo_lo_nuevo_y_solo_a_superadmin(): void
    {
        $this->user->forceFill(['is_superadmin' => false])->save();
        $jefe = User::query()->create(['name' => 'Jefe', 'email' => 'jefe@example.test', 'password' => 'secret123']);
        $jefe->forceFill(['is_superadmin' => true])->save();

        $this->artisan('cuentas:revisar --avisar')->expectsOutputToContain('Todo cuadra')->assertSuccessful();
        Mail::assertNothingQueued();

        $this->cuentasCuadran = false;
        $this->cliente->update(['saldo_credito' => 50]);
        $this->artisan('cuentas:revisar')->assertSuccessful(); // sin --avisar no manda ni guarda
        Mail::assertNothingQueued();
        $this->artisan('cuentas:revisar --avisar');
        $this->artisan('cuentas:revisar --avisar'); // la misma diferencia no se repite
        Mail::assertQueued(RevisionCuentasMail::class, 1);
        Mail::assertQueued(RevisionCuentasMail::class, fn ($m) => $m->hasTo('jefe@example.test') && ! $m->hasTo('ana@example.test') && str_contains($m->render(), 'Deuda de Luis'));
        $this->cliente->update(['saldo_credito' => 80]); // cambió: vuelve a avisar
        $this->artisan('cuentas:revisar --avisar');
        Mail::assertQueued(RevisionCuentasMail::class, 2);

        $this->getJson('/api/superadmin/revision-cuentas')->assertForbidden();
        Sanctum::actingAs($jefe);
        $this->getJson('/api/superadmin/revision-cuentas')->assertOk()->assertJsonCount(1, 'data.hallazgos')->assertJsonPath('data.correos', ['jefe@example.test']);
        $this->cliente->update(['saldo_credito' => 0]);
        $this->postJson('/api/superadmin/revision-cuentas')->assertOk()->assertJsonCount(0, 'data.hallazgos');
        $this->assertCount(1, $this->getJson('/api/superadmin/revision-cuentas')->json('data.hallazgos')); // "Revisar ahora" no pisa la nocturna
    }

    /** MySQL rechazaba estos estados: la columna era un enum. */
    public function test_la_venta_acepta_todos_los_estados_de_factura(): void
    {
        $venta = $this->vender('efectivo');
        foreach (['en_proceso', 'cancellation_requested', 'error', 'timbrado', 'cancelado'] as $estado) {
            $venta->update(['cfdi_status' => $estado]);
            $this->assertSame($estado, $venta->fresh()->cfdi_status);
        }
    }
}
