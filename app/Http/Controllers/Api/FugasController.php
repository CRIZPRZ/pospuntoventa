<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Services\FugasService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FugasController extends Controller
{
    use ScopesBySucursal;

    /** GET /api/fugas?dias=7|30|90 */
    public function index(Request $request, FugasService $fugas)
    {
        $data = $request->validate(['dias' => ['nullable', 'integer', Rule::in([7, 30, 90])]]);

        return response()->json($fugas->analizar((int) app('tenant_id'), $this->sucursalId(), (int) ($data['dias'] ?? 30)));
    }
}
