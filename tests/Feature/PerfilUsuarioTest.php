<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** PUT /api/auth/perfil: el usuario cambia su nombre, correo y contraseña. */
class PerfilUsuarioTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't-perfil', 'email' => 'perfil@example.test', 'plan_estado' => 'trial', 'plan_vigente_hasta' => now()->addDays(5)]);
        $this->user = User::query()->create(['name' => 'Ana', 'email' => 'ana-perfil@example.test', 'password' => 'secreta123', 'empresa_id' => $empresa->id]);
        $this->token = $this->user->createToken('actual')->plainTextToken;
    }

    private function guardar(array $data)
    {
        return $this->withToken($this->token)->putJson('/api/auth/perfil', $data);
    }

    public function test_cambiar_nombre_sin_contrasena(): void
    {
        $this->guardar(['name' => 'Ana López', 'email' => 'ana-perfil@example.test'])->assertOk()->assertJsonPath('user.name', 'Ana López');
    }

    public function test_cambiar_correo_o_contrasena_exige_la_actual(): void
    {
        $this->guardar(['name' => 'Ana', 'email' => 'nuevo@example.test'])->assertStatus(422)->assertJsonValidationErrors('password_actual');
        $this->guardar(['name' => 'Ana', 'email' => 'ana-perfil@example.test', 'password_actual' => 'mala', 'password' => 'nueva12345', 'password_confirmation' => 'nueva12345'])
            ->assertStatus(422)->assertJsonValidationErrors('password_actual');
    }

    public function test_cambiar_contrasena_cierra_las_otras_sesiones(): void
    {
        $otro = $this->user->createToken('otra-pc')->plainTextToken;
        $this->guardar(['name' => 'Ana', 'email' => 'ana-perfil@example.test', 'password_actual' => 'secreta123', 'password' => 'nueva12345', 'password_confirmation' => 'nueva12345'])->assertOk();

        $this->assertTrue(Hash::check('nueva12345', $this->user->fresh()->password));
        $this->assertSame(1, $this->user->tokens()->count()); // solo queda la sesión actual
        $this->assertNotNull(\Laravel\Sanctum\PersonalAccessToken::findToken($this->token));
        $this->assertNull(\Laravel\Sanctum\PersonalAccessToken::findToken($otro));
    }

    public function test_correo_repetido_y_confirmacion(): void
    {
        User::query()->create(['name' => 'B', 'email' => 'ocupado@example.test', 'password' => 'x12345678', 'empresa_id' => $this->user->empresa_id]);
        $this->guardar(['name' => 'Ana', 'email' => 'ocupado@example.test', 'password_actual' => 'secreta123'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->guardar(['name' => 'Ana', 'email' => 'ana-perfil@example.test', 'password_actual' => 'secreta123', 'password' => 'nueva12345', 'password_confirmation' => 'otra'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
