<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Models\Producto;
use App\Services\HistorialProductoService;
use App\Services\KitService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Alta y edición de kits. Se listan, buscan, venden y eliminan como cualquier producto. */
class KitController extends Controller
{
    use ScopesBySucursal;

    public function store(Request $request)
    {
        [$datos, $piezas] = $this->validar($request);
        $kit = DB::transaction(function () use ($datos, $piezas) {
            $kit = Producto::create($datos + ['es_kit' => true, 'activo' => true, 'sucursal_id' => $this->sucursalId()]);
            $kit->piezasKit()->sync($piezas);

            return $kit;
        });

        return response()->json($this->respuesta($kit), 201);
    }

    public function update(Request $request, int $kit)
    {
        $kit = $this->applySucursalScope(Producto::where('es_kit', true))->findOrFail($kit);
        [$datos, $piezas] = $this->validar($request, $kit);
        DB::transaction(function () use ($kit, $datos, $piezas) {
            $antes = $this->contenido($kit);
            $kit->update($datos);
            $kit->piezasKit()->sync($piezas);
            $despues = $this->contenido($kit);
            if ($antes !== $despues) {
                HistorialProductoService::registrar($kit, [['campo' => 'Contenido del kit', 'antes' => $antes, 'despues' => $despues]]);
            }
        });

        return response()->json($this->respuesta($kit));
    }

    private function respuesta(Producto $kit): Producto
    {
        $kit = $kit->fresh(ProductoController::RELACIONES);
        KitService::enriquecer($kit);

        return $kit;
    }

    private function contenido(Producto $kit): string
    {
        return $kit->piezasKit()->orderBy('productos.id')->get()->map(fn ($p) => "{$p->pivot->cantidad} × {$p->nombre}")->implode(', ');
    }

    /** @return array{0: array, 1: array<int, array{cantidad: int}>} */
    private function validar(Request $request, ?Producto $kit = null): array
    {
        $propio = fn (string $tabla) => Rule::exists($tabla, 'id')->where('empresa_id', app('tenant_id'));
        $data = $request->validate([
            'nombre'                    => ['required', 'string', 'max:255'],
            'codigo_barras'             => ['nullable', 'string', 'max:255'],
            'precio'                    => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'categoria_id'              => ['nullable', 'integer', $propio('categorias')],
            'marca_id'                  => ['nullable', 'integer', $propio('marcas')],
            'componentes'               => ['required', 'array', 'min:1', 'max:50'],
            'componentes.*.producto_id' => ['required', 'integer', 'distinct'],
            'componentes.*.cantidad'    => ['required', 'integer', 'min:1', 'max:999'],
        ], ['componentes.required' => 'Agrega los productos que lleva el kit.']);

        $piezas = collect($data['componentes'])->mapWithKeys(fn ($c) => [(int) $c['producto_id'] => ['cantidad' => (int) $c['cantidad']]])->all();
        abort_if(array_sum(array_column($piezas, 'cantidad')) < 2, 422, 'Un kit lleva al menos 2 piezas.');
        abort_if($this->applySucursalScope(Producto::where('es_kit', false))->whereIn('id', array_keys($piezas))->count() !== count($piezas),
            422, 'Uno de los productos ya no existe o es otro kit. Quítalo del kit.');
        abort_if(($granel = Producto::whereIn('id', array_keys($piezas))->whereIn('unidad', array_keys(\App\Support\Cantidad::GRANEL))->value('nombre')) !== null,
            422, "{$granel} se vende a granel y los kits solo llevan piezas.");
        // Con el código repetido el escáner agregaría el otro producto.
        if (filled($data['codigo_barras'] ?? null)) {
            $otro = $this->applySucursalScope(Producto::where('codigo_barras', $data['codigo_barras']))->when($kit, fn ($q) => $q->whereKeyNot($kit->id))->value('nombre');
            abort_if($otro !== null, 422, "Ese código ya lo tiene {$otro}.");
        }
        unset($data['componentes']);

        return [$data, $piezas];
    }
}
