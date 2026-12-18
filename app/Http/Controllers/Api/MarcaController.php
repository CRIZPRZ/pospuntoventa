<?php

namespace App\Http\Controllers\Api;

use App\Models\Marca;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use Illuminate\Http\Request;

class MarcaController extends Controller
{
    use ScopesBySucursal;

    public function index(Request $request)
    {
        $query = $this->applySucursalScope(Marca::query()->orderBy('nombre'));

        if ($request->filled('q')) {
            $query->where('nombre', 'like', "%{$request->q}%");
        }

        if ($request->has('activo')) {
            $query->where('activo', filter_var($request->activo, FILTER_VALIDATE_BOOLEAN));
        }

        return response()->json($query->get());
    }

    public function store(Request $request)
    {
        $data                = $this->validated($request);
        $data['sucursal_id'] = $this->sucursalId();

        return response()->json(Marca::create($data), 201);
    }

    public function show(Marca $marca)
    {
        return response()->json($marca);
    }

    public function update(Request $request, Marca $marca)
    {
        $marca->update($this->validated($request));

        return response()->json($marca->fresh());
    }

    public function destroy(Marca $marca)
    {
        $marca->delete();

        return response()->json(['message' => 'Marca eliminada']);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'nombre'      => ['required', 'string', 'max:255'],
            'descripcion' => ['nullable', 'string'],
            'color'       => ['nullable', 'string', 'max:7'],
            'activo'      => ['nullable', 'boolean'],
        ]);
    }
}
