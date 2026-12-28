<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Models\Categoria;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\Promocion;
use App\Support\Fechas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PromocionController extends Controller
{
    use ScopesBySucursal;

    private const MODELOS = ['productos' => Producto::class, 'categorias' => Categoria::class, 'marcas' => Marca::class];

    /** Lista para administrarlas, con lo vendido en cada una (menos cancelaciones y devoluciones). */
    public function index()
    {
        $promos = $this->applySucursalScope(Promocion::query())->orderByDesc('id')->get();
        $ventas = DB::table('venta_items as i')->join('ventas as v', 'v.id', '=', 'i.venta_id')
            ->whereIn('i.promocion_id', $promos->pluck('id'))->where('v.estado', '!=', 'cancelada')
            ->groupBy('i.promocion_id')->selectRaw('i.promocion_id, SUM(i.cantidad) piezas, SUM(i.subtotal) vendido')
            ->get()->keyBy('promocion_id');
        $nombres = [];
        foreach (self::MODELOS as $aplica => $modelo) {
            $ids = $promos->where('aplica_a', $aplica)->pluck('ids')->flatten()->unique();
            $nombres[$aplica] = $ids->isEmpty() ? collect() : $modelo::whereIn('id', $ids)->pluck('nombre', 'id');
        }

        return response()->json($promos->map(fn (Promocion $p) => $p->toArray() + [
            'objetivos' => collect($p->ids)->filter(fn ($id) => isset($nombres[$p->aplica_a][$id]))
                ->map(fn ($id) => ['id' => $id, 'nombre' => $nombres[$p->aplica_a][$id]])->values(),
            'piezas'    => \App\Support\Cantidad::num($ventas[$p->id]->piezas ?? 0),
            'vendido'   => (float) ($ventas[$p->id]->vendido ?? 0),
        ]));
    }

    /**
     * Las que puede usar el POS (sin permiso: las necesita el cajero). Incluye futuras y terminadas del último
     * año: el POS elige por fecha, también en ventas de días anteriores o si se queda abierto a medianoche.
     *
     * `compra_minima` solo se manda a quien la pide: el POS de la app de Windows 1.0.11 y anteriores falla con un tipo que no conoce.
     */
    public function pos(Request $request)
    {
        // Apagado desde superadmin: el POS deja de aplicarlas, también en las apps ya instaladas.
        if (\App\Models\EmpresaModulo::where('empresa_id', app('tenant_id'))->where('modulo_key', 'promociones')->where('activo', false)->exists()) {
            return response()->json([]);
        }

        return response()->json($this->applySucursalScope(Promocion::query())->where('activo', true)
            ->when(! $request->boolean('compra_minima'), fn ($q) => $q->where('tipo', '!=', 'compra_minima'))
            ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhere('fecha_fin', '>=', now(Fechas::tz())->subYear()->toDateString()))
            ->get(['id', 'nombre', 'tipo', 'lleva', 'paga', 'precio', 'porcentaje', 'minimo', 'monto', 'aplica_a', 'ids', 'fecha_inicio', 'fecha_fin']));
    }

    public function store(Request $request)
    {
        return response()->json(Promocion::create($this->validar($request) + ['sucursal_id' => $this->sucursalId()]), 201);
    }

    public function update(Request $request, int $promocion)
    {
        $promo = $this->buscar($promocion);
        $promo->update($this->validar($request));

        return response()->json($promo->fresh());
    }

    /** Pausar o reanudar. */
    public function toggle(int $promocion)
    {
        $promo = $this->buscar($promocion);
        $promo->update(['activo' => ! $promo->activo]);

        return response()->json($promo);
    }

    public function destroy(int $promocion)
    {
        $this->buscar($promocion)->delete();

        return response()->json(['message' => 'Promoción eliminada']);
    }

    private function buscar(int $id): Promocion
    {
        return $this->applySucursalScope(Promocion::query())->findOrFail($id);
    }

    private function validar(Request $request): array
    {
        $tipo = $request->input('tipo');
        $grupo = in_array($tipo, ['nxm', 'precio_fijo'], true);
        $compra = $tipo === 'compra_minima';
        $data = $request->validate([
            'nombre'       => ['required', 'string', 'max:60'],
            'tipo'         => ['required', Rule::in(['nxm', 'precio_fijo', 'porcentaje', 'compra_minima'])],
            'lleva'        => [Rule::requiredIf($grupo), 'nullable', 'integer', 'min:2', 'max:100'],
            'paga'         => [Rule::requiredIf($tipo === 'nxm'), 'nullable', 'integer', 'min:1'],
            'precio'       => [Rule::requiredIf($tipo === 'precio_fijo'), 'nullable', 'numeric', 'min:0.01', 'max:9999999'],
            'porcentaje'   => [Rule::requiredIf($tipo === 'porcentaje'), 'nullable', 'numeric', 'min:1', 'max:99'],
            'minimo'       => [Rule::requiredIf($compra), 'nullable', 'numeric', 'min:1', 'max:9999999'],
            'monto'        => ['nullable', 'numeric', 'min:0.01'],
            'aplica_a'     => ['required', Rule::in(['todo', ...array_keys(self::MODELOS)])],
            'ids'          => ['required_unless:aplica_a,todo', 'nullable', 'array', 'max:500'],
            'ids.*'        => ['integer', 'distinct'],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin'    => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
        ], ['ids.required_unless' => 'Elige a qué se aplica la promoción.']);

        abort_if($tipo === 'nxm' && $data['paga'] >= $data['lleva'], 422, 'Las piezas que paga deben ser menos que las que se lleva.');
        abort_if($compra && empty($data['porcentaje']) === empty($data['monto']), 422, 'Escribe el descuento: un porcentaje o una cantidad en pesos.');
        abort_if($compra && ($data['monto'] ?? 0) >= $data['minimo'], 422, 'El descuento debe ser menor que la compra mínima.');
        $ids = $data['aplica_a'] === 'todo' ? null : array_map('intval', $data['ids']);
        abort_if($ids && $this->applySucursalScope(self::MODELOS[$data['aplica_a']]::query())->whereIn('id', $ids)->count() !== count($ids),
            422, 'Uno de los elementos elegidos ya no existe. Quítalo y vuelve a guardar.');

        // Solo los campos de su tipo: al cambiar de 3x2 a % no quedan datos del anterior.
        return [
            'nombre' => $data['nombre'], 'tipo' => $tipo, 'aplica_a' => $data['aplica_a'], 'ids' => $ids,
            'lleva' => $grupo ? $data['lleva'] : null, 'paga' => $tipo === 'nxm' ? $data['paga'] : null,
            'precio' => $tipo === 'precio_fijo' ? $data['precio'] : null, 'porcentaje' => $tipo === 'porcentaje' || $compra ? $data['porcentaje'] ?? null : null,
            'minimo' => $compra ? $data['minimo'] : null, 'monto' => $compra ? $data['monto'] ?? null : null,
            'fecha_inicio' => $data['fecha_inicio'], 'fecha_fin' => $data['fecha_fin'] ?? null,
        ];
    }
}
