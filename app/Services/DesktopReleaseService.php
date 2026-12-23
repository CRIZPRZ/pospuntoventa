<?php

namespace App\Services;

use App\Exceptions\DesktopReleaseException;
use App\Models\DesktopRelease;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Ciclo de vida del instalable: generando → borrador → publicada (o retirada / error).
 *
 * - Borradores: `storage/app/private/desktop-releases/{version}`; los negocios no los ven.
 * - Publicadas: `storage/app/public/desktop`, la URL que consultan los equipos (`build.publish`).
 * - `latest.yml` decide qué versión reciben los equipos. SIEMPRE se escribe desde aquí con
 *   `escribirFeed()`, nunca a mano: electron-updater lee de ahí versión, sha512 y `stagingPercentage`.
 */
class DesktopReleaseService
{
    private const PUBLICO = 'desktop';
    private const BORRADORES = 'desktop-releases';
    /** Publicadas cuyos archivos se guardan: sirven para frenar una versión y para descargas parciales. */
    private const CONSERVAR = 3;
    private const MINUTOS_MAXIMOS = 60;

    public function __construct(private GithubDesktopBuilder $github)
    {
    }

    // ── Consulta ─────────────────────────────────────────────────────────────

    public function versiones(): Collection
    {
        $this->adoptarActual();

        return DesktopRelease::orderByDesc('id')->limit(50)->get();
    }

    /** La que reciben los equipos (aunque sea solo una parte de ellos). */
    public function vigente(): ?DesktopRelease
    {
        return $this->publicadas()->first();
    }

    /** La que se manda a negocios nuevos: la última liberada al 100 %, no una en prueba. */
    public function estable(): ?DesktopRelease
    {
        $this->adoptarActual();
        $publicadas = $this->publicadas();

        return $publicadas->firstWhere('porcentaje', 100) ?? $publicadas->first();
    }

    /** Lo nuevo para un equipo que pasó de `$desde` a `$version` (pudo saltarse versiones), de la más nueva a la más vieja. */
    public function novedades(string $version, ?string $desde): Collection
    {
        return DesktopRelease::where('estado', 'publicada')->whereNotNull('notas')->get(['version', 'notas'])
            ->filter(fn ($r) => $desde
                ? version_compare($r->version, $version, '<=') && version_compare($r->version, $desde, '>')
                : $r->version === $version)
            ->sort(fn ($a, $b) => version_compare($b->version, $a->version))->take(5)->values();
    }

    public function sugerida(): string
    {
        $mayor = DesktopRelease::where('estado', '!=', 'error')->pluck('version')
            ->sort(fn ($a, $b) => version_compare($b, $a))->first() ?? '1.0.2';
        [$x, $y, $z] = explode('.', $mayor);

        return "{$x}.{$y}." . ($z + 1);
    }

    public function url(DesktopRelease $release): string
    {
        return $this->publico()->url(self::PUBLICO . '/' . $release->instalador());
    }

    public function rutaBorrador(DesktopRelease $release): string
    {
        return $this->privado()->path($this->carpeta($release) . '/' . $release->instalador());
    }

    // ── Crear ────────────────────────────────────────────────────────────────

    public function generar(string $version, ?string $notas): DesktopRelease
    {
        return Cache::lock('desktop-release-crear', 60)->block(10, function () use ($version, $notas) {
            if (DesktopRelease::where('estado', 'generando')->exists()) {
                throw new DesktopReleaseException('Ya se está generando una versión. Espera a que termine.');
            }
            $this->validarVersion($version);
            $release = DesktopRelease::create([
                'uuid' => (string) Str::uuid(), 'version' => $version, 'notas' => $notas,
                'estado' => 'generando', 'avance' => 'Pidiendo el instalable a GitHub',
            ]);

            try {
                $this->github->generar($release);
            } catch (DesktopReleaseException $e) {
                $release->delete();
                throw $e;
            }

            return $release;
        });
    }

    /** Respaldo: archivos generados a mano con `npm run desktop:dist`. Quedan como borrador. */
    public function subir(array $archivos, ?string $notas): DesktopRelease
    {
        $porExtension = collect($archivos)->keyBy(fn (UploadedFile $f) => strtolower($f->getClientOriginalExtension()));
        if (!$porExtension->has('exe') || !$porExtension->has('yml')) {
            throw new DesktopReleaseException('Selecciona juntos el instalador (.exe) y el archivo latest.yml.');
        }
        $version = self::leerFeed(File::get($porExtension['yml']->getRealPath()))['version'];
        $this->validarVersion($version);

        $release = new DesktopRelease(['uuid' => (string) Str::uuid(), 'version' => $version, 'notas' => $notas]);
        $this->guardarBorrador($release, [
            'exe'      => $porExtension['exe']->getRealPath(),
            'yml'      => $porExtension['yml']->getRealPath(),
            'blockmap' => $porExtension->get('blockmap')?->getRealPath(),
        ]);

        return $release;
    }

    /** Revisa en GitHub las versiones en proceso. Lo corre `desktop:sync` cada minuto. */
    public function sincronizar(): void
    {
        foreach (DesktopRelease::where('estado', 'generando')->get() as $release) {
            try {
                $this->sincronizarUna($release);
            } catch (DesktopReleaseException $e) {
                // Puede ser pasajero (GitHub caído): se reintenta hasta agotar el tiempo.
                $vencida = $release->created_at->lt(now()->subMinutes(self::MINUTOS_MAXIMOS));
                $release->update($vencida ? ['estado' => 'error', 'error' => $e->getMessage()] : ['avance' => $e->getMessage()]);
            } catch (\Throwable $e) {
                Log::error('desktop.sync', ['release' => $release->id, 'error' => $e->getMessage()]);
                $release->update(['estado' => 'error', 'error' => 'No se pudo guardar el instalable en el servidor. Revisa el espacio en disco y genera otra vez.']);
            }
        }
    }

    private function sincronizarUna(DesktopRelease $release): void
    {
        $run = $this->github->ejecucion($release);

        if (!$run || $run['status'] !== 'completed') {
            if ($release->created_at->lt(now()->subMinutes(self::MINUTOS_MAXIMOS))) {
                throw new DesktopReleaseException('GitHub tardó demasiado. Genera la versión otra vez.');
            }
            $release->update([
                'github_run_id' => $run['id'] ?? null,
                'commit_sha'    => $run['head_sha'] ?? null,
                'avance'        => ($run['status'] ?? null) === 'in_progress' ? 'Generando el instalable (tarda unos 10 minutos)' : 'En espera en GitHub',
            ]);

            return;
        }

        $release->update(['github_run_id' => $run['id'], 'commit_sha' => $run['head_sha'] ?? null]);

        if ($run['conclusion'] !== 'success') {
            $release->update(['estado' => 'error', 'error' => $run['conclusion'] === 'cancelled'
                ? 'Se canceló en GitHub.'
                : 'GitHub no pudo generar el instalable. Detalle: ' . ($run['html_url'] ?? '')]);

            return;
        }

        $release->update(['avance' => 'Guardando el instalable en tu servidor']);
        $tmp = $this->privado()->path(self::BORRADORES . '/tmp-' . $release->uuid);
        File::ensureDirectoryExists($tmp);

        try {
            $this->github->descargar($release, "$tmp/build.zip");
            $zip = new \ZipArchive();
            if ($zip->open("$tmp/build.zip") !== true) {
                throw new DesktopReleaseException('El archivo que mandó GitHub llegó dañado.');
            }
            // Solo los nombres esperados: nada de extraer rutas que vengan en el zip.
            $rutas = [];
            foreach (['exe' => $release->instalador(), 'blockmap' => $release->instalador() . '.blockmap', 'yml' => 'latest.yml'] as $tipo => $nombre) {
                $rutas[$tipo] = $zip->locateName($nombre) !== false && $zip->extractTo($tmp, $nombre) ? "$tmp/$nombre" : null;
            }
            $zip->close();
            $this->guardarBorrador($release, $rutas);
        } finally {
            File::deleteDirectory($tmp);
        }
    }

    /** Verifica que el .exe sea el que describe `latest.yml` y lo deja como borrador. */
    private function guardarBorrador(DesktopRelease $release, array $rutas): void
    {
        if (empty($rutas['exe']) || empty($rutas['yml'])) {
            throw new DesktopReleaseException('Faltan archivos del instalable. Genera la versión otra vez.');
        }
        $feed = self::leerFeed(File::get($rutas['yml']));
        $sha512 = base64_encode(hash_file('sha512', $rutas['exe'], true));
        if ($feed['version'] !== $release->version || !hash_equals($feed['sha512'], $sha512)) {
            throw new DesktopReleaseException('El instalador no coincide con su archivo latest.yml. No se guardó.');
        }

        $carpeta = $this->privado()->path($this->carpeta($release));
        File::deleteDirectory($carpeta);
        File::ensureDirectoryExists($carpeta);
        $this->copiar($rutas['exe'], $carpeta . '/' . $release->instalador());
        if (!empty($rutas['blockmap'])) {
            $this->copiar($rutas['blockmap'], $carpeta . '/' . $release->instalador() . '.blockmap');
        }
        $this->igualarDueno(dirname($carpeta), $carpeta, ...File::files($carpeta));

        $release->fill([
            'estado' => 'borrador', 'avance' => null, 'error' => null, 'archivos' => true,
            'sha512' => $sha512, 'tamano' => filesize($carpeta . '/' . $release->instalador()),
        ])->save();
    }

    // ── Publicar ─────────────────────────────────────────────────────────────

    /** Publica un borrador, o cambia a cuántos equipos llega la versión vigente. */
    public function publicar(DesktopRelease $release, int $porcentaje): void
    {
        $this->conLock(function () use ($release, $porcentaje) {
            $this->adoptarActual();
            $release->refresh();
            $vigente = $this->vigente();

            if ($release->estado === 'publicada') {
                if (!$vigente?->is($release)) {
                    throw new DesktopReleaseException('Solo se puede cambiar el alcance de la versión vigente.');
                }
                if ($porcentaje < $release->porcentaje) {
                    throw new DesktopReleaseException('El alcance solo puede aumentar. Para detenerla usa "Frenar".');
                }
            } elseif ($release->estado !== 'borrador') {
                throw new DesktopReleaseException('Solo se puede publicar un borrador.');
            } elseif ($vigente && version_compare($release->version, $vigente->version, '<=')) {
                throw new DesktopReleaseException("Ya está publicada la {$vigente->version}. Los equipos no regresan a una versión anterior; genera una más nueva.");
            } else {
                $origen = $this->privado()->path($this->carpeta($release));
                File::ensureDirectoryExists($this->publico()->path(self::PUBLICO));
                foreach (File::files($origen) as $archivo) {
                    $this->copiar($archivo->getPathname(), $this->publico()->path(self::PUBLICO . '/' . $archivo->getFilename()));
                }
            }

            $release->update(['estado' => 'publicada', 'porcentaje' => $porcentaje, 'publicada_at' => $release->publicada_at ?? now()]);
            $this->escribirFeed();
            $this->privado()->deleteDirectory($this->carpeta($release));
            $this->limpiarViejas();
        });
    }

    /** Frena la versión vigente: los equipos que no la tienen vuelven a ver la anterior. Los ya actualizados se quedan. */
    public function retirar(DesktopRelease $release): void
    {
        $this->conLock(function () use ($release) {
            if (!$this->vigente()?->is($release)) {
                throw new DesktopReleaseException('Solo se puede frenar la versión vigente.');
            }
            if (!$this->publicadas()->skip(1)->first()) {
                throw new DesktopReleaseException('No hay una versión anterior guardada a la cual volver.');
            }
            $release->update(['estado' => 'retirada', 'archivos' => false]);
            $this->escribirFeed(); // primero deja de anunciarse, después se borra
            $this->borrarPublicos($release);
        });
    }

    public function descartar(DesktopRelease $release): void
    {
        if ($release->estado === 'generando') {
            $this->github->cancelar($release);
        } elseif (!in_array($release->estado, ['borrador', 'error'], true)) {
            throw new DesktopReleaseException('Una versión que ya se publicó no se puede borrar del historial.');
        }
        $this->privado()->deleteDirectory($this->carpeta($release));
        $release->delete();
    }

    // ── Internos ─────────────────────────────────────────────────────────────

    /** Publicadas con archivos, de la más nueva a la más vieja. */
    private function publicadas(): Collection
    {
        return DesktopRelease::where('estado', 'publicada')->where('archivos', true)->get()
            ->sort(fn ($a, $b) => version_compare($b->version, $a->version))->values();
    }

    /** `latest.yml` de la versión vigente. JSON es YAML válido, así las notas no pueden romper el archivo. */
    private function escribirFeed(): void
    {
        $r = $this->vigente();
        $feed = [
            'version'     => $r->version,
            'files'       => [['url' => $r->instalador(), 'sha512' => $r->sha512, 'size' => $r->tamano]],
            'path'        => $r->instalador(),
            'sha512'      => $r->sha512,
            'releaseDate' => ($r->publicada_at ?? now())->toIso8601ZuluString('millisecond'),
        ] + ($r->notas ? ['releaseNotes' => $r->notas] : [])
          + ($r->porcentaje < 100 ? ['stagingPercentage' => $r->porcentaje] : []);

        $yml = collect($feed)->map(fn ($v, $k) => $k . ': ' . json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->implode("\n") . "\n";

        // Reemplazo atómico: un equipo que consulte en ese instante nunca lee medio archivo.
        $ruta = $this->publico()->path(self::PUBLICO . '/latest.yml');
        File::replace($ruta, $yml, 0644);
    }

    /** @return array{version: string, sha512: string} */
    private static function leerFeed(string $yml): array
    {
        $campo = fn (string $k) => preg_match("/^{$k}:\s*[\"']?([^\"'\s]+)/m", $yml, $m) ? $m[1] : '';
        $version = $campo('version');
        if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,4}$/', $version) || $campo('sha512') === '') {
            throw new DesktopReleaseException('El archivo latest.yml no es válido.');
        }

        return ['version' => $version, 'sha512' => $campo('sha512')];
    }

    /** La versión que ya estaba en el servidor antes de existir este módulo entra al historial como publicada. */
    private function adoptarActual(): void
    {
        $feed = self::PUBLICO . '/latest.yml';
        if (DesktopRelease::where('estado', 'publicada')->exists() || !$this->publico()->exists($feed)) {
            return;
        }
        try {
            $datos = self::leerFeed($this->publico()->get($feed));
        } catch (DesktopReleaseException) {
            return;
        }
        $release = new DesktopRelease([
            'uuid' => (string) Str::uuid(), 'version' => $datos['version'], 'estado' => 'publicada', 'archivos' => true, 'sha512' => $datos['sha512'],
            'publicada_at' => \Illuminate\Support\Carbon::createFromTimestamp($this->publico()->lastModified($feed)),
        ]);
        $exe = self::PUBLICO . '/' . $release->instalador();
        if ($this->publico()->exists($exe)) {
            $release->tamano = $this->publico()->size($exe);
            $release->save();
        }
    }

    private function validarVersion(string $version): void
    {
        $this->adoptarActual();
        $existe = DesktopRelease::where('version', $version)->where('estado', '!=', 'error')->first();
        if ($existe) {
            throw new DesktopReleaseException("La versión {$version} ya existe." . ($existe->estado === 'borrador' ? ' Descarta el borrador o usa otro número.' : ' Usa otro número.'));
        }
        $vigente = $this->vigente();
        if ($vigente && version_compare($version, $vigente->version, '<=')) {
            throw new DesktopReleaseException("La versión debe ser mayor que la publicada ({$vigente->version}).");
        }
    }

    private function limpiarViejas(): void
    {
        foreach ($this->publicadas()->skip(self::CONSERVAR) as $vieja) {
            $this->borrarPublicos($vieja);
            $vieja->update(['archivos' => false]);
        }
    }

    private function borrarPublicos(DesktopRelease $release): void
    {
        $base = self::PUBLICO . '/' . $release->instalador();
        $this->publico()->delete([$base, "$base.blockmap"]);
    }

    private function copiar(string $origen, string $destino): void
    {
        if (!File::copy($origen, $destino)) {
            throw new \RuntimeException("No se pudo copiar a $destino");
        }
    }

    /** Si el cron corre como root, los archivos deben quedar del usuario de PHP-FPM o no se podrían publicar ni borrar. */
    private function igualarDueno(string ...$rutas): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $base = storage_path('app/public');
        foreach ($rutas as $ruta) {
            @chown($ruta, fileowner($base));
            @chgrp($ruta, filegroup($base));
        }
    }

    private function conLock(\Closure $fn): void
    {
        Cache::lock('desktop-release-publicar', 120)->block(10, $fn);
    }

    private function carpeta(DesktopRelease $release): string
    {
        return self::BORRADORES . '/' . $release->version;
    }

    private function publico()
    {
        return Storage::disk('public');
    }

    private function privado()
    {
        return Storage::disk('local');
    }
}
