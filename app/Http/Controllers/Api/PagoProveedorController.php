<?php

namespace App\Http\Controllers\Api;

use App\Support\Fechas;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Models\PagoProveedor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PagoProveedorController extends Controller
{
    use ScopesBySucursal;

    public function index(Request $request)
    {
        $query = $this->applySucursalScope(
            PagoProveedor::with('proveedor:id,nombre', 'usuario:id,name')->orderByDesc('created_at')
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

        return response()->json(['data' => $query->get()]);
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
        ]);

        $fecha = $this->fechaPago($data['fecha'] ?? null);
        unset($data['fecha']);
        $data['user_id'] = Auth::id();

        $pago = new PagoProveedor($data);
        if ($fecha) {
            $pago->created_at = $fecha;
        }
        $pago->save();
        $pago->load('proveedor:id,nombre', 'usuario:id,name');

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
        ]);

        $fecha = $this->fechaPago($data['fecha'] ?? null);
        unset($data['fecha']);
        $pagoProveedor->fill($data);
        if ($fecha) {
            $pagoProveedor->created_at = $fecha;
        }
        $pagoProveedor->save();
        $pagoProveedor->load('proveedor:id,nombre', 'usuario:id,name');

        return response()->json(['data' => $pagoProveedor]);
    }

    /**
     * Fecha y hora real del pago, capturada en la hora del negocio. Se guarda en
     * `created_at` porque listado, filtro por día y corte ya cuentan por esa columna.
     */
    private function fechaPago(?string $fecha): ?\Carbon\CarbonInterface
    {
        if (! $fecha) {
            return null;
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
