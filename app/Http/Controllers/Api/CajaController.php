<?php

namespace App\Http\Controllers\Api;

use App\Models\Caja;
use App\Models\FondoCaja;
use App\Models\Sucursal;
use App\Http\Controllers\Controller;
use App\Services\CajaDineroService;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CajaController extends Controller
{
    use ScopesBySucursal;

    /** Piezas contadas de cada billete o moneda. Opcional: la app de escritorio anterior no lo manda. */
    private const REGLAS_CONTEO = [
        'conteo'            => ['sometimes', 'nullable', 'array', 'max:30'],
        'conteo.*.valor'    => ['required', 'numeric', 'min:0.01'],
        'conteo.*.cantidad' => ['required', 'integer', 'min:0', 'max:100000'],
    ];

    private function conteo(array $data): ?array
    {
        $piezas = collect($data['conteo'] ?? [])
            ->filter(fn ($p) => (int) $p['cantidad'] > 0)
            ->map(fn ($p) => ['valor' => (float) $p['valor'], 'cantidad' => (int) $p['cantidad']])
            ->sortByDesc('valor')->values()->all();

        return $piezas ? ['piezas' => $piezas] : null;
    }

    private function modoCaja(): string
    {
        $sucursalId = $this->sucursalId();
        if (!$sucursalId) return 'individual';
        $sucursal = Sucursal::find($sucursalId);
        return $sucursal?->modo_caja ?? 'individual';
    }

    public function actual(Request $request)
    {
        $cajaQuery = Caja::with(['user', 'cerradaPor'])->where('estado', 'abierta');

        if ($this->modoCaja() === 'compartida') {
            $this->applySucursalScope($cajaQuery);
        } else {
            $cajaQuery->where('user_id', $request->user()->id);
            $this->applySucursalScope($cajaQuery);
        }

        $caja = $cajaQuery->latest('abierta_at')->first();

        if (! $caja) {
            return response()->json(['message' => 'No hay caja abierta'], 404);
        }

        // Lo que entró/salió por caja chica y grande cambia el efectivo que debe haber.
        return response()->json($caja->toArray() + app(CajaDineroService::class)->resumenCaja($caja));
    }

    /** Lo que necesita la pantalla Abrir caja. Mismo valor que valida abrir(). */
    public function apertura()
    {
        $pos = app(ConfiguracionController::class)->mergedConfig()['pos'] ?? [];

        return response()->json(['fondo_minimo_apertura' => (float) ($pos['fondo_minimo_apertura'] ?? 0)]);
    }

    public function abrir(Request $request)
    {
        $data = $request->validate([
            'fondo_inicial'  => ['required', 'numeric', 'min:0'],
            'notas'          => ['nullable', 'string'],
            'observaciones'  => ['nullable', 'string'],
        ]);

        // El mínimo se validaba solo en el frontend (AbrirCaja.jsx): desktop viejo o la API
        // directa podían abrir caja por debajo. Misma config (pos por sucursal) que usa la UI.
        $pos    = app(ConfiguracionController::class)->mergedConfig()['pos'] ?? [];
        $minimo = (float) ($pos['fondo_minimo_apertura'] ?? 0);
        if ($minimo > 0 && (float) $data['fondo_inicial'] < $minimo) {
            return response()->json([
                'message' => 'El fondo mínimo para abrir caja es $' . number_format($minimo, 2) . '.',
            ], 422);
        }

        if ($this->modoCaja() === 'compartida') {
            // Verificar que no haya caja abierta en esta sucursal (por cualquier usuario)
            $cajaQ = Caja::where('estado', 'abierta');
            $this->applySucursalScope($cajaQ);
            if ($cajaQ->exists()) {
                return response()->json(['message' => 'Ya hay una caja abierta en esta sucursal'], 422);
            }
        } else {
            // Verificar solo la caja del usuario actual
            $abierta = Caja::where('user_id', $request->user()->id)
                ->where('estado', 'abierta')
                ->exists();
            if ($abierta) {
                return response()->json(['message' => 'Ya tienes una caja abierta'], 422);
            }
        }

        $caja = Caja::create([
            'user_id'       => $request->user()->id,
            'sucursal_id'   => $this->sucursalId(),
            'fondo_inicial' => $data['fondo_inicial'],
            'abierta_at'    => now(),
            'estado'        => 'abierta',
            'observaciones' => $data['observaciones'] ?? $data['notas'] ?? null,
        ]);

        return response()->json($caja, 201);
    }

    public function cerrar(Request $request)
    {
        $data = $request->validate([
            'efectivo_contado' => ['required', 'numeric', 'min:0'],
            'notas'            => ['nullable', 'string'],
            'observaciones'    => ['nullable', 'string'],
            // Parte de lo contado que se pasa a otra caja en el mismo cierre.
            'guardar'          => ['sometimes', 'nullable', 'array'],
            'guardar.fondo_id' => ['required_with:guardar', 'integer'],
            'guardar.monto'    => ['required_with:guardar', 'numeric', 'min:0.01', 'lte:efectivo_contado'],
        ] + self::REGLAS_CONTEO, ['guardar.monto.lte' => 'No puedes pasar más de lo que contaste.']);

        $caja = $this->cajaParaCerrar($request);
        if (! $caja) {
            return response()->json(['message' => 'No hay caja abierta para cerrar'], 404);
        }

        $destino = null;
        if (! empty($data['guardar'])) {
            $destino = FondoCaja::where('sucursal_id', $caja->sucursal_id)->where('activo', true)->find($data['guardar']['fondo_id']);
            abort_unless($destino, 422, 'Esa caja ya no está disponible.');
        }

        $caja = DB::transaction(function () use ($caja, $data, $destino, $request) {
            $contado = (float) $data['efectivo_contado'];
            $nota    = $data['observaciones'] ?? $data['notas'] ?? null;
            $conteo  = $this->conteo($data);
            if ($destino) {
                $monto = round((float) $data['guardar']['monto'], 2);
                app(CajaDineroService::class)->guardarAlCerrar($caja, $destino, $monto, $request->user());
                $nota = collect([$nota, 'Se contaron $' . number_format($contado, 2, '.', '') . ' y se pasaron $' . number_format($monto, 2, '.', '') . " a {$destino->nombre}"])->filter()->implode("\n");
                $contado = round($contado - $monto, 2); // lo que se queda en la caja
                $conteo  = ($conteo ?? []) + ['guardado' => $monto, 'guardado_en' => $destino->nombre];
            }

            return $this->cerrarCaja($caja, $contado, $nota, $request->user()->id, conteo: $conteo);
        });

        return response()->json($caja);
    }

    /**
     * Quiénes pueden recibir la caja al cambiar de turno: usuarios del negocio (sin el
     * actual). `tiene_caja_abierta` = ya tiene su propia caja abierta en esta sucursal.
     */
    public function receptores(Request $request)
    {
        $yo = $request->user();
        $abiertas = $this->applySucursalScope(Caja::where('estado', 'abierta'))->pluck('user_id')->all();

        $usuarios = \App\Models\User::query()
            ->where('empresa_id', $yo->empresa_id)
            ->where('id', '!=', $yo->id)
            ->where(fn ($q) => $q->whereNull('is_superadmin')->orWhere('is_superadmin', false))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'tiene_caja_abierta' => $this->modoCaja() === 'individual' && in_array($u->id, $abiertas, true),
            ]);

        return response()->json(['data' => $usuarios]);
    }

    /**
     * Entrega de turno: cierra la caja con el conteo y en el mismo paso abre la caja de
     * quien la recibe con ese mismo conteo como fondo inicial. Todo o nada.
     */
    public function entregar(Request $request)
    {
        $data = $request->validate([
            'efectivo_contado' => ['required', 'numeric', 'min:0'],
            // Efectivo físico que pasa al siguiente turno. Si no viene, es el contado
            // (difiere cuando el conteo incluye tickets de gasto pagados de la caja).
            'efectivo_entregado' => ['nullable', 'numeric', 'min:0'],
            'recibe_user_id'   => ['required', 'integer'],
            'notas'            => ['nullable', 'string'],
        ] + self::REGLAS_CONTEO, [
            'recibe_user_id.required' => 'Elige a quién le entregas la caja.',
        ]);

        $yo = $request->user();
        $recibe = \App\Models\User::query()->where('empresa_id', $yo->empresa_id)->find($data['recibe_user_id']);
        if (! $recibe || $recibe->is_superadmin) {
            return response()->json(['message' => 'Ese usuario no es de tu negocio.'], 422);
        }
        if ($recibe->id === $yo->id) {
            return response()->json(['message' => 'No puedes entregarte la caja a ti mismo.'], 422);
        }

        $caja = $this->cajaParaCerrar($request);
        if (! $caja) {
            return response()->json(['message' => 'No hay caja abierta para entregar'], 404);
        }

        $resultado = DB::transaction(function () use ($caja, $data, $yo, $recibe) {
            if ($this->modoCaja() === 'individual') {
                $yaTiene = $this->applySucursalScope(Caja::where('estado', 'abierta')->where('user_id', $recibe->id))
                    ->lockForUpdate()->exists();
                abort_if($yaTiene, 422, "{$recibe->name} ya tiene una caja abierta. Que la cierre primero o entrégale el efectivo en esa caja.");
            }

            $contado = (float) $data['efectivo_contado'];
            $fondo   = (float) ($data['efectivo_entregado'] ?? $contado);
            $cerrada = $this->cerrarCaja($caja, $contado, $data['notas'] ?? null, $yo->id, $recibe->id, $this->conteo($data));

            $nueva = Caja::create([
                'user_id'             => $recibe->id,
                'sucursal_id'         => $cerrada->sucursal_id,
                'fondo_inicial'       => $fondo,
                'abierta_at'          => now(),
                'estado'              => 'abierta',
                'recibida_de_caja_id' => $cerrada->id,
                'observaciones'       => "Recibida de {$yo->name} (entrega de turno) con $" . number_format($fondo, 2, '.', ''),
            ]);

            return ['cerrada' => $cerrada, 'nueva' => $nueva->fresh(['user'])];
        });

        return response()->json($resultado);
    }

    /** Caja que cierra/entrega el usuario: la de la sucursal (compartida) o la suya (individual). */
    private function cajaParaCerrar(Request $request): ?Caja
    {
        if ($this->modoCaja() === 'compartida') {
            // Cierra la caja abierta de la sucursal (cualquier usuario puede cerrarla)
            $cajaQ = Caja::where('estado', 'abierta')->latest('abierta_at');
            $this->applySucursalScope($cajaQ);

            return $cajaQ->first();
        }

        return Caja::where('user_id', $request->user()->id)
            ->where('estado', 'abierta')
            ->latest('abierta_at')
            ->first();
    }

    /** Cierra con el conteo. Llamar dentro de una transacción. */
    private function cerrarCaja(Caja $caja, float $efectivoContado, ?string $nota, int $userId, ?int $entregadaA = null, ?array $conteo = null): Caja
    {
        // Bloqueada: un retiro o una venta simultánea no puede quedar fuera del cierre.
        $caja = Caja::lockForUpdate()->findOrFail($caja->id);
        abort_if($caja->estado !== 'abierta', 422, 'Esta caja ya se cerró.');
        $esperado      = app(CajaDineroService::class)->resumenCaja($caja)['efectivo_esperado'];
        $observaciones = collect([
            $caja->observaciones,
            $nota,
            'Efectivo contado: $' . number_format($efectivoContado, 2, '.', ''),
        ])->filter()->implode("\n");

        $caja->update([
            'cerrada_at'       => now(),
            'cerrada_por'      => $userId,
            'entregada_a'      => $entregadaA,
            'estado'           => 'cerrada',
            'efectivo_contado' => $efectivoContado,
            'conteo'           => $conteo,
            'diferencia'       => round($efectivoContado - $esperado, 2),
            'observaciones'    => $observaciones,
        ]);

        return $caja->fresh(['user', 'cerradaPor', 'entregadaA']);
    }

    public function cortes(Request $request)
    {
        $query = $this->applySucursalScope(Caja::with(['user', 'cerradaPor', 'entregadaA:id,name'])->latest('abierta_at'));

        if (! $request->user()->hasRole('admin')) {
            $query->where('user_id', $request->user()->id);
        }

        $cortes = $query->paginate($request->integer('per_page', 50));

        $cortes->getCollection()->transform(function ($corte) {
            if ($corte->cerrada_por) {
                $corte->setAttribute('cerrada_por_nombre', $corte->cerradaPor?->name);
            }
            $corte->setAttribute('entregada_a_nombre', $corte->entregadaA?->name);
            return $corte;
        });

        return response()->json($cortes);
    }

    /** Detalle de un turno: cómo se contó y de dónde sale lo que debía haber. */
    public function corte(Request $request, Caja $caja)
    {
        // Mismo alcance que cortes(): la sucursal activa y, si no es admin, solo las suyas.
        $visible = $this->applySucursalScope(Caja::whereKey($caja->id));
        if (! $request->user()->hasRole('admin')) {
            $visible->where('user_id', $request->user()->id);
        }
        abort_unless($visible->exists(), 404, 'No se encontró ese turno.');

        $caja->load(['user:id,name', 'cerradaPor:id,name', 'entregadaA:id,name']);
        $resumen  = app(CajaDineroService::class)->resumenCaja($caja);
        $guardado = (float) ($caja->conteo['guardado'] ?? 0);
        $abierta  = $caja->estado === 'abierta';
        // Ya cerrada, lo esperado es lo que se calculó al cerrar. Lo que se pasó a otra caja
        // en el cierre se contó antes de salir: se suma de los dos lados.
        $esperado = $abierta || $caja->diferencia === null
            ? $resumen['efectivo_esperado']
            : (float) $caja->efectivo_contado - (float) $caja->diferencia;

        return response()->json([
            'id'               => $caja->id,
            'estado'           => $caja->estado,
            'abierta_at'       => $caja->abierta_at,
            'cerrada_at'       => $caja->cerrada_at,
            'abierta_por'      => $caja->user?->name,
            'cerrada_por'      => $caja->cerradaPor?->name,
            'entregada_a'      => $caja->entregadaA?->name,
            'fondo_inicial'    => (float) $caja->fondo_inicial,
            'ventas_efectivo'  => (float) $caja->total_efectivo,
            'entradas'         => $resumen['entradas_movimientos'],
            'salidas'          => round($resumen['salidas_movimientos'] - $guardado, 2),
            'abonos_clientes'  => $resumen['abonos_clientes'],
            'anticipos_pedidos' => $resumen['anticipos_pedidos'],
            'pagos_proveedores' => $resumen['pagos_proveedores'],
            // Ventas que cambiaron ya cerrado el turno (p. ej. una cancelación).
            'cambios_despues'  => round($esperado - $resumen['efectivo_esperado'], 2),
            'esperado'         => round($esperado + $guardado, 2),
            'contado'          => $abierta ? null : round((float) $caja->efectivo_contado + $guardado, 2),
            'diferencia'       => $abierta ? null : (float) $caja->diferencia,
            'piezas'           => $caja->conteo['piezas'] ?? [],
            'guardado'         => $guardado,
            'guardado_en'      => $caja->conteo['guardado_en'] ?? null,
            'se_quedo'         => $abierta ? null : (float) $caja->efectivo_contado,
            'observaciones'    => $caja->observaciones,
        ]);
    }
}
