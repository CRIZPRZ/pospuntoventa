<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\DesktopRelease;
use App\Models\LicenseDevice;
use App\Services\DesktopReleaseService;
use App\Services\GithubDesktopBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Superadmin → Instalable: generar, probar, publicar y frenar versiones de la app de Windows. */
class DesktopReleaseController extends Controller
{
    public function __construct(private DesktopReleaseService $service)
    {
    }

    public function index(GithubDesktopBuilder $github)
    {
        $versiones = $this->service->versiones();

        return response()->json(['data' => [
            'github_configurado' => $github->configurado(),
            'sugerida'  => $this->service->sugerida(),
            'vigente'   => $this->service->vigente()?->version,
            'estable'   => $this->service->estable()?->version,
            'versiones' => $versiones->map(fn ($r) => $this->fila($r)),
            'equipos'   => LicenseDevice::with('license.empresa:id,nombre')
                ->where('is_active', true)->whereNull('revoked_at')->orderByDesc('last_seen_at')->limit(500)->get()
                ->map(fn ($d) => [
                    'id'         => $d->id,
                    'empresa'    => $d->license?->empresa?->nombre,
                    'nombre'     => $d->device_name,
                    'version'    => $d->app_version,
                    'visto_at'   => $d->last_seen_at,
                ]),
        ]]);
    }

    /** Público: la app de Windows lo muestra una vez después de actualizarse. Son las mismas notas de latest.yml. */
    public function novedades(Request $request)
    {
        $data = $request->validate(['version' => ['required', 'string', 'max:15'], 'desde' => ['nullable', 'string', 'max:15']]);

        return response()->json(['data' => $this->service->novedades($data['version'], $data['desde'] ?? null)]);
    }

    /** Versión publicada, para el pie del menú en la web. */
    public function version()
    {
        return response()->json(['version' => $this->service->vigente()?->version]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'regex:/^(0|[1-9]\d{0,2})\.(0|[1-9]\d{0,2})\.(0|[1-9]\d{0,3})$/'],
            'notas'   => ['nullable', 'string', 'max:2000'],
        ], ['version.regex' => 'Escribe la versión con tres números, por ejemplo 1.0.3.']);

        return response()->json(['data' => $this->fila($this->service->generar($data['version'], $data['notas'] ?? null))], 201);
    }

    public function subir(Request $request)
    {
        $data = $request->validate([
            'files'   => ['required', 'array', 'min:2', 'max:3'],
            'files.*' => ['file', 'max:512000'],
            'notas'   => ['nullable', 'string', 'max:2000'],
        ], ['files.min' => 'Selecciona juntos el instalador (.exe) y el archivo latest.yml.']);

        return response()->json(['data' => $this->fila($this->service->subir($data['files'], $data['notas'] ?? null))], 201);
    }

    public function publicar(Request $request, DesktopRelease $release)
    {
        $data = $request->validate(['porcentaje' => ['required', 'integer', 'in:10,25,50,100']]);
        $this->service->publicar($release, $data['porcentaje']);

        return response()->json(['data' => $this->fila($release->fresh())]);
    }

    public function retirar(DesktopRelease $release)
    {
        $this->service->retirar($release);

        return response()->json(['data' => $this->fila($release->fresh())]);
    }

    public function destroy(DesktopRelease $release)
    {
        $this->service->descartar($release);

        return response()->json(['message' => 'Versión descartada.']);
    }

    /** Descarga de un borrador con enlace firmado: el navegador no manda el token en una descarga normal. */
    public function descargarBorrador(DesktopRelease $release)
    {
        abort_unless($release->estado === 'borrador' && is_file($this->service->rutaBorrador($release)), 404);

        return response()->download($this->service->rutaBorrador($release));
    }

    private function fila(DesktopRelease $r): array
    {
        return $r->only(['id', 'version', 'estado', 'avance', 'notas', 'error', 'porcentaje', 'commit_sha', 'tamano', 'archivos', 'created_at', 'publicada_at']) + [
            'url' => match (true) {
                $r->estado === 'borrador' => url(URL::temporarySignedRoute('desktop-releases.borrador', now()->addHours(2), ['release' => $r->id], false)),
                $r->estado === 'publicada' && $r->archivos => $this->service->url($r),
                default => null,
            },
        ];
    }
}
