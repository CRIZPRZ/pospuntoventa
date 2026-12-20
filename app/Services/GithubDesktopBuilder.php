<?php

namespace App\Services;

use App\Exceptions\DesktopReleaseException;
use App\Models\DesktopRelease;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Pide a GitHub Actions que genere el instalable (`.github/workflows/desktop-release.yml` del frontend)
 * y trae el resultado. El nombre de la ejecución incluye el uuid de la versión: así se encuentra cuál es.
 */
class GithubDesktopBuilder
{
    private const WORKFLOW = 'desktop-release.yml';

    public function configurado(): bool
    {
        return (bool) config('services.github_desktop.token');
    }

    public function generar(DesktopRelease $release): void
    {
        $this->llamar(fn ($http) => $http->post('actions/workflows/' . self::WORKFLOW . '/dispatches', [
            'ref'    => config('services.github_desktop.ref'),
            'inputs' => ['version' => $release->version, 'release_id' => $release->uuid],
        ]));
    }

    /** Ejecución de GitHub de esta versión; null si todavía no aparece. */
    public function ejecucion(DesktopRelease $release): ?array
    {
        if ($release->github_run_id) {
            return $this->llamar(fn ($http) => $http->get("actions/runs/{$release->github_run_id}"))->json();
        }

        $runs = $this->llamar(fn ($http) => $http->get('actions/workflows/' . self::WORKFLOW . '/runs', [
            'event' => 'workflow_dispatch', 'per_page' => 30,
        ]))->json('workflow_runs', []);

        return collect($runs)->first(fn ($r) => str_contains($r['display_title'] ?? '', $release->uuid));
    }

    public function cancelar(DesktopRelease $release): void
    {
        $run = $this->ejecucion($release);
        if ($run && $run['status'] !== 'completed') {
            $this->llamar(fn ($http) => $http->post("actions/runs/{$run['id']}/cancel"));
        }
    }

    /** Descarga el zip con los archivos generados a `$destino`. */
    public function descargar(DesktopRelease $release, string $destino): void
    {
        $artifact = collect($this->llamar(fn ($http) => $http->get("actions/runs/{$release->github_run_id}/artifacts"))->json('artifacts', []))
            ->first(fn ($a) => $a['name'] === 'eventpos-desktop' && !($a['expired'] ?? false));

        if (!$artifact) {
            throw new DesktopReleaseException('GitHub terminó, pero no dejó el instalable. Genera la versión otra vez.');
        }
        $this->llamar(fn ($http) => $http->timeout(600)->sink($destino)->get("actions/artifacts/{$artifact['id']}/zip"));
    }

    /** @param  callable(PendingRequest): Response  $peticion */
    private function llamar(callable $peticion): Response
    {
        if (!$this->configurado()) {
            throw new DesktopReleaseException('Falta la clave de GitHub en el servidor (GITHUB_DESKTOP_TOKEN).');
        }

        try {
            $respuesta = $peticion(
                Http::baseUrl('https://api.github.com/repos/' . config('services.github_desktop.repo') . '/')
                    ->withToken(config('services.github_desktop.token'))
                    ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'])
                    ->timeout(20)
            );
        } catch (ConnectionException) {
            throw new DesktopReleaseException('No se pudo conectar con GitHub. Intenta en un momento.');
        }

        if ($respuesta->failed()) {
            throw new DesktopReleaseException(match ($respuesta->status()) {
                401 => 'GitHub no aceptó la clave: está mal copiada o ya venció.',
                403, 429 => 'GitHub rechazó la petición: la clave necesita el permiso "Actions: Read and write", o se acabaron los minutos del plan.',
                404 => 'GitHub no encontró el repositorio o el generador. Revisa que la clave tenga acceso al repositorio y que los cambios estén subidos.',
                default => "GitHub respondió con un error ({$respuesta->status()}). Intenta en un momento.",
            });
        }

        return $respuesta;
    }
}
