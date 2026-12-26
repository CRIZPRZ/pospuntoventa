<?php

namespace Tests\Feature;

use App\Models\ConfiguracionSucursal;
use App\Models\Empresa;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** El ticket se imprime como se diseña, y el servidor solo escribe en impresoras. */
class TicketVentaTest extends TestCase
{
    use RefreshDatabase;

    private Venta $venta;

    private Sucursal $sucursal;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Cache::flush();
        Storage::fake('public');
        $empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't', 'email' => 't@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addYear()]);
        $this->sucursal = Sucursal::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Centro', 'activo' => true]);
        app()->instance('tenant_id', $empresa->id);
        app()->instance('sucursal_id', $this->sucursal->id);
        $this->user = User::factory()->create(['empresa_id' => $empresa->id]);
        foreach (['ver ventas', 'realizar ventas', 'gestionar configuracion'] as $p) {
            Permission::findOrCreate($p);
        }
        $this->user->givePermissionTo(['ver ventas', 'realizar ventas', 'gestionar configuracion']);
        Sanctum::actingAs($this->user);
        $this->venta = Venta::query()->create([
            'empresa_id' => $empresa->id, 'sucursal_id' => $this->sucursal->id, 'user_id' => $this->user->id, 'folio' => 'V-000001',
            'ticket_token' => 'token-prueba', 'subtotal' => 90, 'descuento' => 10, 'impuesto' => 0, 'total' => 90, 'tipo_pago' => 'credito', 'estado' => 'completada',
        ]);
        $this->venta->items()->create(['nombre_producto' => 'Café', 'cantidad' => 2, 'precio_unitario' => 50, 'descuento' => 10, 'subtotal' => 90]);
    }

    private function config(array $config): void
    {
        ConfiguracionSucursal::query()->updateOrCreate(['sucursal_id' => $this->sucursal->id], ['empresa_id' => $this->sucursal->empresa_id, 'config' => $config]);
        Cache::flush();
    }

    private function headers(): array
    {
        return ['X-Sucursal-ID' => (string) $this->sucursal->id];
    }

    public function test_el_ticket_armado_llega_igual_a_la_impresora_de_red(): void
    {
        config(['app.impresion_servidor' => true]);
        $impresora = stream_socket_server('tcp://127.0.0.1:0');
        $puerto = (int) substr(strrchr(stream_socket_get_name($impresora, false), ':'), 1);
        $this->config(['impresion' => ['conexion_tipo' => 'red', 'impresora_ip' => '127.0.0.1', 'impresora_puerto' => $puerto]]);
        $bytes = "\x1B\x40Caf\x82\n\x1D\x56\x00";

        $this->postJson("/api/ventas/{$this->venta->id}/imprimir-termico", ['datos' => base64_encode($bytes)], $this->headers())->assertOk();
        $this->assertSame($bytes, stream_get_contents(stream_socket_accept($impresora, 2)));

        $this->postJson('/api/configuracion/prueba-impresion', ['datos' => base64_encode($bytes), 'impresion' => ['conexion_tipo' => 'red', 'impresora_ip' => '127.0.0.1', 'impresora_puerto' => $puerto]], $this->headers())->assertOk();
        $this->assertSame($bytes, stream_get_contents(stream_socket_accept($impresora, 2)));

        // App anterior: no manda el ticket armado.
        $this->postJson("/api/ventas/{$this->venta->id}/imprimir-termico", ['ancho_papel' => '58'], $this->headers())->assertOk();
        $texto = stream_get_contents(stream_socket_accept($impresora, 2));
        $this->assertStringContainsString("\n".str_repeat('-', 32)."\n", $texto);
        $this->assertStringNotContainsString('IVA', $texto);
    }

    public function test_en_la_nube_no_imprime_el_servidor_y_nunca_escribe_en_archivos(): void
    {
        $archivo = tempnam(sys_get_temp_dir(), 'imp');
        $prueba = fn (array $impresion) => $this->postJson('/api/configuracion/prueba-impresion', ['datos' => base64_encode('hola'), 'impresion' => $impresion], $this->headers());

        config(['app.impresion_servidor' => false]);
        $prueba(['conexion_tipo' => 'red', 'impresora_ip' => '127.0.0.1', 'impresora_puerto' => 3306])->assertStatus(422);
        $this->getJson('/api/configuracion', $this->headers())->assertJsonPath('impresion_servidor', false);

        config(['app.impresion_servidor' => true]);
        foreach ([$archivo, "/dev/usb/lp0/../../..{$archivo}", "/dev/usb/lp0\n"] as $ruta) {
            $prueba(['conexion_tipo' => 'usb', 'dispositivo_usb' => $ruta])->assertStatus(422);
        }
        $this->assertSame('', file_get_contents($archivo));
        unlink($archivo);
    }

    public function test_el_logo_se_puede_leer_para_imprimirlo(): void
    {
        $this->getJson('/api/configuracion/logo', $this->headers())->assertNotFound();
        Storage::disk('public')->putFileAs('config/'.$this->sucursal->empresa_id, UploadedFile::fake()->image('a.png', 20, 20), 'logo_1.png');
        $this->user->revokePermissionTo('gestionar configuracion'); // también lo imprime el cajero
        $this->get('/api/configuracion/logo', $this->headers())->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_el_pdf_de_whatsapp_respeta_el_diseno_del_ticket(): void
    {
        $datos = null;
        View::composer('ticket.venta', function ($vista) use (&$datos) { $datos = $vista->getData(); });
        $html = function () use (&$datos) {
            $this->get('/t/'.$this->venta->fresh()->ticket_token)->assertOk()->assertHeader('Content-Type', 'application/pdf');

            return view('ticket.venta', collect($datos)->only(['venta', 'empresa', 'ticket', 'logoUrl', 'config', 'documentos'])->all())->render();
        };

        $this->config(['nombre_comercial' => 'Bella Centro', 'ticket' => ['pie_ticket' => 'Vuelve pronto', 'encabezado' => 'Abierto diario']]);
        $completo = $html();
        foreach (['Bella Centro', 'Vuelve pronto', 'Abierto diario', 'A crédito', 'V-000001</div>', $this->user->name, 'Descuento'] as $t) {
            $this->assertStringContainsString($t, $completo);
        }
        $this->assertStringNotContainsString('Pagada', $completo);

        $this->config(['ticket' => ['pie_ticket' => null, 'mostrar_folio' => false, 'mostrar_cajero' => false, 'mostrar_descuento' => false]]);
        $corto = $html();
        foreach (['Gracias por su compra', 'V-000001</div>', 'Cajero:', 'Descuento'] as $t) {
            $this->assertStringNotContainsString($t, $corto);
        }
    }
}
