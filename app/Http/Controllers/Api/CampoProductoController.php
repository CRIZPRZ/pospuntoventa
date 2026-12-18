<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CampoProducto;
use App\Models\Producto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Campos personalizados de producto (Talla, Color…). Lectura con `ver productos`,
 * cambios con `gestionar productos`.
 */
class CampoProductoController extends Controller
{
    public function index()
    {
        return CampoProducto::query()->orderBy('orden')->orderBy('id')->get();
    }

    public function store(Request $request)
    {
        $campo = CampoProducto::create($this->validar($request));

        return response()->json($campo, 201);
    }

    public function update(Request $request, CampoProducto $campo)
    {
        $campo->update($this->validar($request, $campo));

        return $campo->fresh();
    }

    /** Borra el campo y su valor en todos los productos del negocio. */
    public function destroy(CampoProducto $campo)
    {
        DB::transaction(function () use ($campo) {
            $llave = (string) $campo->id;
            Producto::withTrashed()->whereNotNull('atributos')->select(['id', 'atributos'])->chunkById(500, function ($productos) use ($llave) {
                foreach ($productos as $p) {
                    $attrs = $p->atributos ?? [];
                    if (array_key_exists($llave, $attrs)) {
                        unset($attrs[$llave]);
                        // Sin eventos: no es un cambio de stock ni de datos del producto que deba sincronizarse.
                        Producto::withTrashed()->whereKey($p->id)->update(['atributos' => $attrs ? json_encode($attrs) : null]);
                    }
                }
            });
            $campo->delete();
        });

        return response()->json(['message' => 'Campo eliminado']);
    }

    private function validar(Request $request, ?CampoProducto $campo = null): array
    {
        $data = $request->validate([
            'nombre'           => [$campo ? 'sometimes' : 'required', 'string', 'max:60',
                Rule::unique('campos_producto', 'nombre')->where('empresa_id', app('tenant_id'))->ignore($campo?->id)],
            'tipo'             => [$campo ? 'sometimes' : 'required', Rule::in(CampoProducto::TIPOS)],
            'opciones'         => ['nullable', 'array', 'max:200'],
            'opciones.*'       => ['string', 'max:100'],
            'mostrar_en_tabla' => ['sometimes', 'boolean'],
            'orden'            => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ], [
            'nombre.unique' => 'Ya existe un campo con ese nombre.',
        ]);

        if (array_key_exists('nombre', $data)) {
            $data['nombre'] = trim($data['nombre']);
        }
        if (array_key_exists('opciones', $data)) {
            $data['opciones'] = collect($data['opciones'] ?? [])->map(fn ($o) => trim($o))->filter()->unique()->values()->all() ?: null;
        }

        return $data;
    }
}
