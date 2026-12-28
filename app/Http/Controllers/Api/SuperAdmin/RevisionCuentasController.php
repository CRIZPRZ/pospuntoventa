<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\SuperAdminConfig;
use App\Services\RevisionCuentasService;

class RevisionCuentasController extends Controller
{
    /** Resultado de la última revisión nocturna. `revisado_at` null = todavía no corre ninguna. */
    public function show(RevisionCuentasService $service)
    {
        $guardado = SuperAdminConfig::get(RevisionCuentasService::LLAVE) ?? ['revisado_at' => null, 'hallazgos' => []];

        return response()->json(['data' => $guardado + ['correos' => $service->correos()]]);
    }

    /** Revisa en este momento, sin guardar ni mandar correo. */
    public function store(RevisionCuentasService $service)
    {
        return response()->json(['data' => $service->ejecutar(false) + ['correos' => $service->correos()]]);
    }
}
