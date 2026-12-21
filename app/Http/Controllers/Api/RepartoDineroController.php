<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Models\ApartadoDinero;
use App\Models\RepartoDinero;
use App\Services\RepartoDineroService;
use App\Support\Fechas;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Reparto de lo vendido entre deudas, gastos fijos y ahorro. Solo registro: no mueve caja. */
class RepartoDineroController extends Controller
{
    use ScopesBySucursal;

    public function __construct(private RepartoDineroService $service)
    {
    }

    public function apartados()
    {
        return response()->json(['data' => $this->service->apartados()]);
    }

    public function guardarApartado(Request $request, ?ApartadoDinero $apartado = null)
    {
        $data = $request->validate([
            'nombre'      => ['required', 'string', 'max:60'],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'tipo'        => ['required', Rule::in(['deuda', 'gasto', 'ahorro'])],
            'regla'       => ['required', Rule::in(['porcentaje', 'fijo'])],
            'valor'       => ['required', 'numeric', 'gt:0', $request->input('regla') === 'porcentaje' ? 'max:100' : 'max:9999999'],
            'frecuencia'  => ['nullable', Rule::in(ApartadoDinero::FRECUENCIAS)],
            'meta'        => [Rule::requiredIf($request->input('tipo') === 'deuda'), 'nullable', 'numeric', 'gt:0', 'max:99999999'],
            'prioridad'   => ['required', 'integer', 'min:1', 'max:99'],
            'activo'      => ['sometimes', 'boolean'],
        ], [
            'valor.max'      => $request->input('regla') === 'porcentaje' ? 'El porcentaje no puede pasar de 100.' : 'El monto es demasiado grande.',
            'meta.required'  => 'Escribe cuánto debes en total.',
        ]);
        if ($data['tipo'] !== 'deuda') {
            $data['meta'] = null;
        }
        // La frecuencia solo tiene sentido con monto fijo (un % ya es proporcional a lo vendido).
        $data['frecuencia'] = $data['regla'] === 'fijo' ? ($data['frecuencia'] ?? 'reparto') : 'reparto';

        $apartado ? $apartado->update($data) : $apartado = ApartadoDinero::create($data);

        return response()->json(['data' => $apartado->fresh()], $request->isMethod('post') ? 201 : 200);
    }

    public function borrarApartado(ApartadoDinero $apartado)
    {
        // Con historial se desactiva para no perder cuánto se le ha repartido.
        if ($apartado->items()->exists()) {
            $apartado->update(['activo' => false]);

            return response()->json(['message' => 'Tiene repartos guardados: se desactivó y ya no recibe dinero.']);
        }
        $apartado->delete();

        return response()->json(['message' => 'Apartado eliminado.']);
    }

    public function sugerencia(Request $request)
    {
        $data = $this->periodo($request);

        return response()->json(['data' => $this->service->sugerir($data['desde'], $data['hasta'], $this->sucursalId())]);
    }

    public function index()
    {
        return response()->json(['data' => $this->applySucursalScope(RepartoDinero::query())
            ->with(['items.apartado:id,nombre,tipo', 'user:id,name'])
            ->orderByDesc('desde')->orderByDesc('id')->limit(100)->get()]);
    }

    public function store(Request $request)
    {
        $data = $this->periodo($request) + $request->validate([
            'items'               => ['required', 'array', 'min:1'],
            'items.*.apartado_id' => ['required', 'integer'],
            'items.*.monto'       => ['required', 'numeric', 'min:0', 'max:99999999'],
            'nota'                => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json(['data' => $this->service->registrar($data, $this->sucursalId(), $request->user()->id)], 201);
    }

    public function destroy(RepartoDinero $reparto)
    {
        abort_if($this->sucursalId() && $reparto->sucursal_id !== $this->sucursalId(), 404);
        $reparto->delete();

        return response()->json(['message' => 'Reparto eliminado. Lo que se le había dado a cada apartado se descontó.']);
    }

    private function periodo(Request $request): array
    {
        return $request->validate([
            'desde' => ['required', 'date_format:Y-m-d', 'before_or_equal:hasta'],
            'hasta' => ['required', 'date_format:Y-m-d', 'before_or_equal:' . Fechas::hoy()],
        ], [
            'desde.before_or_equal' => 'La fecha inicial no puede ser después de la final.',
            'hasta.before_or_equal' => 'No se puede repartir lo que todavía no se vende.',
        ]);
    }
}
