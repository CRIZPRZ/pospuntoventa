<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Caja;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Support\Facades\Storage;

/** Pasos de "Configura tu negocio" según lo que de verdad existe, no lo que recuerda cada navegador. */
class PrimerosPasosController extends Controller
{
    public function __invoke(ConfiguracionController $configuracion)
    {
        $empresaId = app()->bound('tenant_id') ? app('tenant_id') : null;
        abort_unless($empresaId, 404);

        $empresa = $configuracion->mergedConfig()['empresa'] ?? [];
        $conDatos = collect(['rfc', 'direccion', 'telefono', 'email', 'sitio_web'])->contains(fn ($c) => filled($empresa[$c] ?? null));

        return response()->json(['data' => [
            'empresa'  => $conDatos || Storage::disk('public')->files("config/{$empresaId}") !== [],
            'producto' => Producto::query()->exists(),
            'caja'     => Caja::query()->exists(),
            'venta'    => Venta::query()->exists(),
            'equipo'   => User::query()->where('empresa_id', $empresaId)->count() > 1,
        ]]);
    }
}
