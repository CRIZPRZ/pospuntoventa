<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Services\MetaVentaService;

/** Avance hacia la meta de venta del día y de la semana. Lo ve cualquier usuario (también cajeros, en el POS). */
class MetaVentaController extends Controller
{
    use ScopesBySucursal;

    public function avance(MetaVentaService $service)
    {
        return response()->json(['data' => $service->avance($this->sucursalId())]);
    }
}
