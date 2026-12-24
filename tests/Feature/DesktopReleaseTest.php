<?php

namespace Tests\Feature;

use App\Models\DesktopRelease;
use App\Models\User;
use App\Services\DesktopReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Instalable de Windows: generar en GitHub → borrador → publicar por partes → frenar. */
class DesktopReleaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('public');
        Storage::fake('local');
        config(['services.github_desktop.token' => 'clave-de-prueba']);
        $this->entrar(true);

        // Lo que hay hoy en producción: la 1.0.2 subida a mano.
        $exe = 'exe-1.0.2';
        Storage::disk('public')->put('desktop/EventPOS-Installer-1.0.2.exe', $exe);
        Storage::disk('public')->put('desktop/latest.yml', $this->yml('1.0.2', $exe));
    }

    private function entrar(bool $superadmin): void
    {
        $u = User::query()->create(['name' => 'S', 'email' => uniqid() . '@example.test', 'password' => 'secret123']);
        $u->forceFill(['is_superadmin' => $superadmin])->save();
        Sanctum::actingAs($u);
    }

    private function yml(string $version, string $exe): string
    {
        $sha = base64_encode(hash('sha512', $exe, true));

        return "version: $version\nfiles:\n  - url: EventPOS-Installer-$version.exe\n    sha512: $sha\n    size: 9\npath: EventPOS-Installer-$version.exe\nsha512: $sha\nreleaseDate: '2026-08-12T22:15:38.175Z'\n";
    }

    private function feed(): string
    {
        return Storage::disk('public')->get('desktop/latest.yml');
    }

    private function borrador(string $version): int
    {
        $exe = "exe-$version";

        return $this->postJson('/api/superadmin/desktop-releases/subir', ['notas' => "Cambios: \"$version\"\nstagingPercentage: 0", 'files' => [
            UploadedFile::fake()->createWithContent("EventPOS-Installer-$version.exe", $exe),
            UploadedFile::fake()->createWithContent('latest.yml', $this->yml($version, $exe)),
            UploadedFile::fake()->createWithContent("EventPOS-Installer-$version.exe.blockmap", 'b'),
        ]])->assertCreated()->assertJsonPath('data.estado', 'borrador')->json('data.id');
    }

    private function github(string $status, ?string $conclusion, string $exe = 'exe-1.0.3', ?string $yml = null): void
    {
        $zip = tempnam(sys_get_temp_dir(), 'zip');
        $z = new \ZipArchive();
        $z->open($zip, \ZipArchive::OVERWRITE);
        $z->addFromString('EventPOS-Installer-1.0.3.exe', $exe);
        $z->addFromString('EventPOS-Installer-1.0.3.exe.blockmap', 'b');
        $z->addFromString('latest.yml', $yml ?? $this->yml('1.0.3', 'exe-1.0.3'));
        $z->close();

        Http::fake([
            '*/dispatches' => Http::response(null, 204),
            '*/workflows/*/runs*' => fn () => Http::response(['workflow_runs' => [
                ['id' => 1, 'display_title' => 'otra', 'status' => 'completed', 'conclusion' => 'success', 'head_sha' => 'x'],
                ['id' => 77, 'display_title' => 'EventPOS 1.0.3 · ' . DesktopRelease::where('version', '1.0.3')->value('uuid'), 'status' => $status, 'conclusion' => $conclusion, 'head_sha' => 'abc', 'html_url' => 'https://github.test/77'],
            ]]),
            '*/runs/77/artifacts' => Http::response(['artifacts' => [['id' => 5, 'name' => 'eventpos-desktop', 'expired' => false]]]),
            '*/artifacts/5/zip' => Http::response(file_get_contents($zip)),
        ]);
    }

    public function test_genera_en_github_y_queda_como_borrador_sin_tocar_lo_publicado(): void
    {
        $antes = $this->feed();
        $this->getJson('/api/superadmin/desktop-releases')->assertOk()
            ->assertJsonPath('data.vigente', '1.0.2')->assertJsonPath('data.sugerida', '1.0.3');

        $this->github('completed', 'success');
        $this->postJson('/api/superadmin/desktop-releases', ['version' => '1.0.3', 'notas' => 'x'])->assertCreated()->assertJsonPath('data.estado', 'generando');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/dispatches') && $r['inputs']['version'] === '1.0.3' && $r['ref'] === 'main');
        $this->postJson('/api/superadmin/desktop-releases', ['version' => '1.0.4'])->assertStatus(422); // una a la vez

        $this->artisan('desktop:sync')->assertSuccessful();

        $r = DesktopRelease::firstWhere('version', '1.0.3');
        $this->assertSame(['borrador', 77, 'abc'], [$r->estado, $r->github_run_id, $r->commit_sha]);
        $this->assertSame($antes, $this->feed());
        Storage::disk('public')->assertMissing('desktop/EventPOS-Installer-1.0.3.exe');
        $this->assertSame(['desktop-releases/1.0.3'], Storage::disk('local')->directories('desktop-releases')); // sin temporales

        // El borrador se baja solo con enlace firmado.
        $url = $this->getJson('/api/superadmin/desktop-releases')->json('data.versiones.0.url');
        $this->get($url)->assertOk()->assertDownload('EventPOS-Installer-1.0.3.exe');
        $this->get(strtok($url, '?'))->assertForbidden();
    }

    public function test_fallos_de_github(): void
    {
        $this->github('in_progress', null);
        $this->postJson('/api/superadmin/desktop-releases', ['version' => '1.0.3'])->assertCreated();
        app(DesktopReleaseService::class)->sincronizar();
        $this->assertSame('generando', DesktopRelease::firstWhere('version', '1.0.3')->estado);

        $this->travel(61)->minutes();
        app(DesktopReleaseService::class)->sincronizar();
        $this->assertSame('error', DesktopRelease::firstWhere('version', '1.0.3')->estado);
    }

    public function test_archivo_alterado_no_se_guarda(): void
    {
        $this->github('completed', 'success', exe: 'otro');
        $this->postJson('/api/superadmin/desktop-releases', ['version' => '1.0.3'])->assertCreated();
        app(DesktopReleaseService::class)->sincronizar();
        $this->assertNotSame('borrador', DesktopRelease::firstWhere('version', '1.0.3')->estado);
        Storage::disk('local')->assertMissing('desktop-releases/1.0.3/EventPOS-Installer-1.0.3.exe');
    }

    public function test_clave_rechazada_o_faltante_no_deja_version_colgada(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Bad credentials'], 401)]);
        $this->postJson('/api/superadmin/desktop-releases', ['version' => '1.0.3'])->assertStatus(422)->assertJsonFragment(['message' => 'GitHub no aceptó la clave: está mal copiada o ya venció.']);
        config(['services.github_desktop.token' => null]);
        $this->postJson('/api/superadmin/desktop-releases', ['version' => '1.0.3'])->assertStatus(422);
        $this->assertSame(0, DesktopRelease::where('version', '1.0.3')->count());
    }

    public function test_publica_por_partes_y_frena(): void
    {
        $id = $this->borrador('1.0.3');
        $this->postJson("/api/superadmin/desktop-releases/$id/publicar", ['porcentaje' => 10])->assertOk();

        $this->assertMatchesRegularExpression('/^version: "1\.0\.3"$/m', $this->feed());
        // Las notas no pueden inyectar llaves en el archivo: solo cuenta la real.
        $this->assertSame(1, preg_match_all('/^stagingPercentage: (\d+)$/m', $this->feed(), $m));
        $this->assertSame('10', $m[1][0]);
        $this->getJson('/api/superadmin/desktop-releases')->assertJsonPath('data.vigente', '1.0.3')->assertJsonPath('data.estable', '1.0.2');

        $this->postJson("/api/superadmin/desktop-releases/$id/publicar", ['porcentaje' => 100])->assertOk();
        $this->assertDoesNotMatchRegularExpression('/^stagingPercentage/m', $this->feed());

        $this->postJson("/api/superadmin/desktop-releases/$id/retirar")->assertOk()->assertJsonPath('data.estado', 'retirada');
        $this->assertMatchesRegularExpression('/^version: "1\.0\.2"$/m', $this->feed());
        Storage::disk('public')->assertMissing('desktop/EventPOS-Installer-1.0.3.exe');
        Storage::disk('public')->assertExists('desktop/EventPOS-Installer-1.0.2.exe');

        // No queda otra anterior, y el número retirado no se reutiliza.
        $this->postJson('/api/superadmin/desktop-releases/' . DesktopRelease::firstWhere('version', '1.0.2')->id . '/retirar')->assertStatus(422);
        $this->getJson('/api/superadmin/desktop-releases')->assertJsonPath('data.sugerida', '1.0.4');
    }

    public function test_conserva_tres_publicadas_y_no_publica_hacia_atras(): void
    {
        $vieja = $this->borrador('1.0.3');
        foreach (['1.0.4', '1.0.5', '1.0.10'] as $v) {
            $this->postJson('/api/superadmin/desktop-releases/' . $this->borrador($v) . '/publicar', ['porcentaje' => 100])->assertOk();
            $this->getJson('/api/desktop-releases/version')->assertOk()->assertExactJson(['version' => $v]);
        }
        Storage::disk('public')->assertMissing('desktop/EventPOS-Installer-1.0.2.exe');
        Storage::disk('public')->assertExists('desktop/EventPOS-Installer-1.0.4.exe');
        $this->postJson("/api/superadmin/desktop-releases/$vieja/publicar", ['porcentaje' => 100])->assertStatus(422);
        $this->deleteJson("/api/superadmin/desktop-releases/$vieja")->assertOk();
    }

    public function test_solo_superadmin(): void
    {
        $this->entrar(false);
        $this->getJson('/api/superadmin/desktop-releases')->assertForbidden();
        $this->postJson('/api/superadmin/desktop-releases', ['version' => '1.0.3'])->assertForbidden();
    }

    public function test_novedades_solo_de_versiones_publicadas_y_desde_la_que_tenia_el_equipo(): void
    {
        foreach ([['1.0.8', 'publicada', 'A'], ['1.0.9', 'publicada', 'B'], ['1.0.10', 'publicada', 'C'], ['1.0.11', 'borrador', 'D'], ['1.0.7', 'publicada', null]] as [$v, $e, $n]) {
            DesktopRelease::create(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'version' => $v, 'estado' => $e, 'notas' => $n]);
        }
        $ver = fn (string $q) => $this->getJson("/api/desktop-releases/novedades?{$q}")->assertOk()->json('data.*.notas');
        $this->assertSame(['C', 'B'], $ver('version=1.0.10&desde=1.0.8'));
        $this->assertSame(['C'], $ver('version=1.0.10'));
        $this->assertSame([], $ver('version=1.0.11'));
        $this->assertSame([], $ver('version=1.0.7'));
        $this->assertSame([], $ver('version=1.0.10&desde=1.0.10'));
        $this->getJson('/api/desktop-releases/novedades')->assertStatus(422);
    }
}
