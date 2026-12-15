<?php

namespace Tests\Feature;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Fechas;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FechasNegocioTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_venta_de_las_7_pm_cuenta_en_el_dia_del_negocio_no_en_el_utc(): void
    {
        config(['app.business_timezone' => 'America/Mexico_City']);
        // 19:00 en México del 15 = 01:00 UTC del 16
        $venta = Carbon::parse('2026-12-16 01:00:00', 'UTC');

        [$ini, $fin] = Fechas::rangoDia('2026-12-15');
        $this->assertTrue($venta->between($ini, $fin));

        [$ini16, $fin16] = Fechas::rangoDia('2026-12-16');
        $this->assertFalse($venta->between($ini16, $fin16));
    }

    public function test_hoy_usa_la_zona_del_negocio(): void
    {
        config(['app.business_timezone' => 'America/Mexico_City']);
        Carbon::setTestNow(Carbon::parse('2026-12-16 03:00:00', 'UTC')); // 21:00 del 15 en México
        $this->assertSame('2026-12-15', Fechas::hoy());
    }

    public function test_agrupar_por_dia_usa_la_zona_del_negocio(): void
    {
        config(['app.business_timezone' => 'America/Mexico_City']);
        $dia = DB::selectOne('select '.Fechas::sqlDia('?').' as d', ['2026-12-16 01:00:00'])->d;
        $this->assertSame('2026-12-15', $dia);
    }

    public function test_token_solo_guarda_last_used_at_cada_5_minutos(): void
    {
        $user = User::query()->create(['name' => 'U', 'email' => 'u@example.test', 'password' => 'secret123']);
        $plain = $user->createToken('t')->plainTextToken;
        $token = PersonalAccessToken::findToken($plain);
        $this->assertInstanceOf(PersonalAccessToken::class, $token);

        $token->forceFill(['last_used_at' => now()->subMinute()])->saveQuietly();
        $antes = $token->fresh()->last_used_at;

        $token->forceFill(['last_used_at' => now()])->save();
        $this->assertTrue($token->fresh()->last_used_at->equalTo($antes), 'no debe escribir antes de 5 min');

        $token->forceFill(['last_used_at' => now()->subMinutes(6)])->saveQuietly();
        $token = $token->fresh();
        $token->forceFill(['last_used_at' => now()])->save();
        $this->assertTrue($token->fresh()->last_used_at->greaterThan(now()->subMinute()), 'debe escribir pasados 5 min');
    }
}
