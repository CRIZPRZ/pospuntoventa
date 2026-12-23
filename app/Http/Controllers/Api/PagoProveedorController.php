<?php

namespace App\Http\Controllers\Api;

use App\Support\Fechas;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Models\Caja;
use App\Models\PagoProveedor;
use App\Services\CajaDineroService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PagoProveedorController extends Controller
{
    use ScopesBySucursal;

    private const RELACIONES = ['proveedor:id,nombre', 'usuario:id,name', 'caja:id,user_id,estado', 'caja.user:id,name'];

    public function __construct(private CajaDineroService $dinero)
    {
    }

    public function index(Request $request)
    {
        $query = $this->applySucursalScope(
            PagoProveedor::with(self::RELACIONES)->orderByDesc('created_at')
        );

        if ($request->filled('fecha')) {
            $query->whereBetween('created_at', Fechas::rangoDia($request->fecha));
        }

        if ($request->filled('proveedor_id')) {
            $query->where('proveedor_id', $request->proveedor_id);
        }

        if ($request->filled('metodo_pago')) {
            $query->where('metodo_pago', $request->metodo_pago);
        }

        // Cajas abiertas de donde puede salir un pago en efectivo; `sugerida` = la que se elige sola.
        $sugerida = $this->cajaSugerida($request->user())?->id;
        $cajas = $this->cajasAbiertas()->with('user:id,name')->get()
            ->map(fn (Caja $c) => ['id' => $c->id, 'nombre' => $c->user?->name, 'sugerida' => $c->id === $sugerida]);

        return response()->json(['data' => $query->get(), 'cajas' => $cajas]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'proveedor_id' => 'nullable|exists:proveedores,id',
            'concepto'     => 'required|string|max:255',
            'monto'        => 'required|numeric|min:0.01',
            'metodo_pago'  => 'required|in:efectivo,tarjeta,transferencia',
            'referencia'   => 'nullable|string|max:255',
            'notas'        => 'nullable|string',
            'fecha'        => 'nullable|date',
            'caja_id'      => 'nullable|integer',
        ]);

        $fecha = $this->fechaPago($data['fecha'] ?? null);
        unset($data['fecha'], $data['caja_id']);
        $data['user_id'] = Auth::id();

        $pago = new PagoProveedor($data);
        if ($fecha) {
            $pago->created_at = $fecha;
        }
        $this->guardar($pago, $request);
        $pago->load(self::RELACIONES);

        return response()->json(['data' => $pago], 201);
    }

    public function update(Request $request, PagoProveedor $pagoProveedor)
    {
        $data = $request->validate([
            'proveedor_id' => 'nullable|exists:proveedores,id',
            'concepto'     => 'required|string|max:255',
            'monto'        => 'required|numeric|min:0.01',
            'metodo_pago'  => 'required|in:efectivo,tarjeta,transferencia',
            'referencia'   => 'nullable|string|max:255',
            'notas'        => 'nullable|string',
            'fecha'        => 'nullable|date',
            'caja_id'      => 'nullable|integer',
        ]);

        $fecha = $this->fechaPago($data['fecha'] ?? null, $pagoProveedor->created_at);
        unset($data['fecha'], $data['caja_id']);
        $pagoProveedor->fill($data);
        if ($fecha) {
            $pagoProveedor->created_at = $fecha;
        }
        $this->guardar($pagoProveedor, $request);
        $pagoProveedor->load(self::RELACIONES);

        return response()->json(['data' => $pagoProveedor]);
    }

    /**
     * Guarda el pago y decide de qué caja salió el efectivo, para restarlo de lo que debe haber.
     * `caja_id` en la petición: id = salió de esa caja; null = no salió de la caja. Si no viene (otro día, o
     * la app de escritorio anterior) se usa la sugerida en un pago nuevo y no se cambia al editar.
     */
    private function guardar(PagoProveedor $pago, Request $request): void
    {
        DB::transaction(function () use ($pago, $request) {
            $elegida = $request->exists('caja_id');
            $anterior = $pago->getOriginal('caja_id');
            $id = $elegida ? $request->input('caja_id') : ($pago->exists ? $anterior : $this->cajaSugerida($request->user())?->id);
            if ($pago->metodo_pago !== 'efectivo') {
                $id = null;
            }

            // Bloqueada: el pago no puede entrar mientras se está cerrando ese turno.
            $caja = $id ? $this->applySucursalScope(Caja::whereKey($id))->lockForUpdate()->first() : null;
            $esLaMisma = $caja && $caja->id === $anterior;
            if ($caja?->estado !== 'abierta' && ! $esLaMisma) {
                abort_if($id && $elegida, 422, 'Esa caja ya se cerró. Elige otra o "No salió de la caja".');
                $caja = null;
            }
            // Un pago de un día anterior al turno no salió de él.
            if ($caja && ($pago->created_at ?? now())->lt(Fechas::inicioDia($caja->abierta_at->copy()->tz(Fechas::tz())->toDateString()))) {
                $caja = null;
            }
            if ($caja?->estado === 'abierta') {
                $hay = $this->dinero->resumenCaja($caja)['efectivo_esperado'] + ($esLaMisma ? (float) $pago->getOriginal('monto') : 0);
                if (round((float) $pago->monto - $hay, 2) > 0) {
                    abort_if($elegida || $esLaMisma, 422, 'No alcanza: en la caja hay $' . number_format($hay, 2) . '. Si el dinero no salió de ahí, elige "No salió de la caja".');
                    $caja = null;
                }
            }

            $pago->caja_id = $caja?->id;
            if ($elegida || $pago->metodo_pago !== 'efectivo') {
                $pago->fuera_de_caja = $pago->metodo_pago === 'efectivo' && ! $id;
            }
            $pago->save();
        });
    }

    private function cajasAbiertas()
    {
        return $this->applySucursalScope(Caja::where('estado', 'abierta'))->orderBy('id');
    }

    /** La caja abierta de quien registra; si no tiene, la única abierta de la sucursal. */
    private function cajaSugerida($user): ?Caja
    {
        if ($propia = $this->dinero->cajaAbierta($user, $this->sucursalId())) {
            return $propia;
        }
        $abiertas = $this->cajasAbiertas()->limit(2)->get();

        return $abiertas->count() === 1 ? $abiertas[0] : null;
    }

    /**
     * Fecha real del pago (día del negocio). Se guarda en `created_at` porque listado,
     * filtro por día y corte ya cuentan por esa columna. Con solo día (`Y-m-d`): hoy = ahora,
     * otro día = mediodía de ese día; al editar sin cambiar el día se conserva la hora.
     * También acepta fecha y hora (`Y-m-d\TH:i`).
     */
    private function fechaPago(?string $fecha, ?\Carbon\CarbonInterface $actual = null): ?\Carbon\CarbonInterface
    {
        if (! $fecha) {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            if ($actual && $actual->copy()->tz(Fechas::tz())->toDateString() === $fecha) {
                return null;
            }
            if ($fecha === Fechas::hoy()) {
                return now();
            }
            $fecha .= ' 12:00';
        }

        $momento = \Illuminate\Support\Carbon::parse($fecha, Fechas::tz())->utc();
        if ($momento->gt(now()->addMinutes(5))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['fecha' => 'La fecha no puede ser futura.']);
        }
        if ($momento->lt(now()->subYear())) {
            throw \Illuminate\Validation\ValidationException::withMessages(['fecha' => 'La fecha no puede ser de hace más de un año.']);
        }

        return $momento;
    }

    public function destroy(PagoProveedor $pagoProveedor)
    {
        $pagoProveedor->delete();
        return response()->json(['message' => 'Pago eliminado']);
    }
}
