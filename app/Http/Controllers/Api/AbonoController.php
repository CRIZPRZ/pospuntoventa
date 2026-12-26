<?php

namespace App\Http\Controllers\Api;

use App\Models\Abono;
use App\Models\Caja;
use App\Models\Venta;
use App\Models\Cliente;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Services\CajaDineroService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AbonoController extends Controller
{
    use ScopesBySucursal;

    private const RELACIONES = ['venta', 'cliente', 'caja:id,user_id,estado', 'caja.user:id,name'];

    public function __construct(private CajaDineroService $dinero)
    {
    }

    public function index(Request $request)
    {
        $query = $this->applySucursalScope(
            Abono::with(self::RELACIONES)->latest()
        );

        if ($request->filled('cliente_id')) {
            $query->where('cliente_id', $request->cliente_id);
        }

        if ($request->filled('venta_id')) {
            $query->where('venta_id', $request->venta_id);
        }

        return response()->json($query->get());
    }

    /** Cajas abiertas a las que puede entrar un abono en efectivo; `sugerida` = la que se elige sola. */
    public function cajas(Request $request)
    {
        return response()->json(['data' => $this->dinero->opciones($request->user(), $this->sucursalId())]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'cliente_id' => ['required', 'exists:clientes,id'],
            'venta_id' => ['nullable', 'exists:ventas,id'],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'metodo_pago' => ['required', Rule::in(['efectivo', 'tarjeta', 'transferencia'])],
            'referencia' => ['nullable', 'string', 'max:255'],
            'notas' => ['nullable', 'string'],
            'caja_id' => ['nullable', 'integer'],
        ]);

        $result = DB::transaction(function () use ($data, $request) {
            $cliente = Cliente::lockForUpdate()->findOrFail($data['cliente_id']);

            if ($data['venta_id'] ?? null) {
                $venta = Venta::findOrFail($data['venta_id']);

                if ($venta->tipo_pago !== 'credito' || $venta->devolucion_de_id) {
                    abort(422, 'La venta no es a crédito');
                }

                if ($venta->estado === 'cancelada') {
                    abort(422, 'No se pueden hacer abonos a una venta cancelada');
                }

                if ($venta->cliente_id !== $cliente->id) {
                    abort(422, 'La venta no pertenece a este cliente');
                }
            }

            $caja = $this->cajaDestino($data['metodo_pago'], $request);

            $abono = Abono::create([
                'venta_id' => $data['venta_id'] ?? null,
                'cliente_id' => $cliente->id,
                'monto' => $data['monto'],
                'metodo_pago' => $data['metodo_pago'],
                'referencia' => $data['referencia'] ?? null,
                'notas' => $data['notas'] ?? null,
                'caja_id' => $caja?->id,
                'fuera_de_caja' => $data['metodo_pago'] === 'efectivo' && $request->exists('caja_id') && ! $caja,
                'user_id' => $request->user()->id,
            ]);

            $cliente->decrement('saldo_credito', $data['monto']);

            return $abono->load(self::RELACIONES);
        });

        return response()->json($result, 201);
    }

    /**
     * Caja a la que entra el efectivo, para sumarlo a lo que debe haber. `caja_id` en la petición: id = entró a
     * esa caja; null = no entró a la caja. Si no viene (app de escritorio anterior) se usa la sugerida.
     */
    private function cajaDestino(string $metodo, Request $request): ?Caja
    {
        if ($metodo !== 'efectivo') {
            return null;
        }
        $elegida = $request->exists('caja_id');
        $id = $elegida ? $request->input('caja_id') : $this->dinero->cajaSugerida($request->user(), $this->sucursalId())?->id;

        // Bloqueada: el abono no puede entrar mientras se está cerrando ese turno.
        $caja = $id ? $this->applySucursalScope(Caja::whereKey($id))->lockForUpdate()->first() : null;
        if ($caja?->estado !== 'abierta') {
            abort_if($id && $elegida, 422, 'Esa caja ya se cerró. Elige otra o "No entró a la caja".');

            return null;
        }

        return $caja;
    }

    public function resumen(Cliente $cliente)
    {
        $ventasCredito = Venta::where('cliente_id', $cliente->id)
            ->where('tipo_pago', 'credito')
            ->where('estado', '!=', 'cancelada')
            ->whereNull('devolucion_de_id')
            ->with(['abonos', 'devoluciones.pagos'])
            ->latest()
            ->get();

        // Lo devuelto que bajó la deuda de cada venta (negativo).
        $devuelto = fn ($venta) => (float) $venta->devoluciones->flatMap->pagos->where('metodo', 'credito')->sum('monto');
        $totalVentas = $ventasCredito->sum(fn ($v) => (float) $v->total + $devuelto($v));
        $totalAbonos = $cliente->abonos()->sum('monto');
        $saldoPendiente = (float) $cliente->saldo_credito;
        $limiteCredito = (float) $cliente->limite_credito;
        $disponible = max(0, $limiteCredito - $saldoPendiente);

        return response()->json([
            'cliente' => $cliente,
            'limite_credito' => $limiteCredito,
            'saldo_credito' => $saldoPendiente,
            'credito_disponible' => $disponible,
            'total_ventas_credito' => $totalVentas,
            'total_abonos' => $totalAbonos,
            'ventas_pendientes' => $ventasCredito->map(function ($venta) use ($devuelto) {
                $totalAbonado = $venta->abonos->sum('monto');
                return [
                    'id' => $venta->id,
                    'folio' => $venta->folio,
                    'total' => (float) $venta->total,
                    'abonado' => (float) $totalAbonado,
                    'pendiente' => round((float) $venta->total + $devuelto($venta) - $totalAbonado, 2),
                    'fecha' => $venta->created_at,
                ];
            }),
        ]);
    }
}
