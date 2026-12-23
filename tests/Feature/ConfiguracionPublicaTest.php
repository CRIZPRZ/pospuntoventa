<?php

namespace Tests\Feature;

use App\Models\Configuracion;
use App\Models\ConfiguracionSucursal;
use App\Models\Empresa;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** El vendedor ve logo, nombre y tickets del negocio, pero nunca contraseñas ni llaves. */
class ConfiguracionPublicaTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Cache::flush();
        Storage::fake('public');
        $empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't', 'email' => 't@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addYear()]);
        $sucursal = Sucursal::query()->create(['empresa_id' => $empresa->id, 'nombre' => 'Centro', 'activo' => true]);
        app()->instance('tenant_id', $empresa->id);
        app()->instance('sucursal_id', $sucursal->id);
        Configuracion::query()->create(['empresa_id' => $empresa->id, 'config' => [
            'empresa'     => ['nombre' => 'Bella', 'telefono' => '722'],
            'facturacion' => ['activa' => true, 'csd_subido' => true, 'facturapi_live_key' => 'SECRETO-PAC'],
            'whatsapp'    => ['auto_send_ticket' => true, 'last_error' => 'SECRETO-WA'],
            'loyalty'     => ['activo' => true],
            'nueva'       => ['llave' => 'SECRETO-NUEVO'],
        ]]);
        ConfiguracionSucursal::query()->create(['empresa_id' => $empresa->id, 'sucursal_id' => $sucursal->id, 'config' => [
            'nombre_comercial' => 'Bella Centro', 'pos' => ['descuento_max' => 10], 'ticket' => ['pie_ticket' => 'Vuelve pronto'],
            'notificaciones' => ['smtp_password' => 'SECRETO-SMTP'],
        ]]);
        Storage::disk('public')->put("config/{$empresa->id}/logo_1.png", 'x');
        $this->user = User::query()->create(['name' => 'Vero', 'email' => 'v@example.test', 'password' => 'secret123', 'empresa_id' => $empresa->id]);
        Sanctum::actingAs($this->user);
    }

    public function test_vendedor_recibe_lo_del_negocio_sin_secretos(): void
    {
        $r = $this->getJson('/api/configuracion')->assertOk()
            ->assertJsonPath('nombre_comercial', 'Bella Centro')->assertJsonPath('empresa.nombre', 'Bella')
            ->assertJsonPath('pos.descuento_max', 10)->assertJsonPath('ticket.pie_ticket', 'Vuelve pronto')
            ->assertJsonPath('loyalty.activo', true)->assertJsonPath('whatsapp.auto_send_ticket', true)
            ->assertJsonPath('facturacion.lista', true);
        $this->assertStringContainsString('logo_1.png', $r->json('empresa.logo_url'));
        $this->assertStringNotContainsString('SECRETO', $r->getContent());
        $this->assertArrayNotHasKey('notificaciones', $r->json());

        $this->putJson('/api/configuracion', ['nombre_comercial' => 'Otro'])->assertForbidden();
    }

    public function test_quien_configura_la_recibe_completa(): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate('gestionar configuracion', 'web'));
        $this->getJson('/api/configuracion')->assertOk()->assertJsonPath('notificaciones.smtp_password', 'SECRETO-SMTP');
    }
}
