<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Models\FondoCaja;
use App\Models\MovimientoCaja;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\CajaDineroService;
use App\Support\Fechas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Cajas del negocio: la principal (con la que se vende, siempre existe) y las que cree el
 * administrador. Crear/editar/eliminar cajas y cancelar movimientos: solo admin.
 * En las cajas `solo_admin` los demás pueden meter dinero, pero no ver el saldo ni sacarlo.
 */
class FondoCajaController extends Controller
{
    use ScopesBySucursal;

    public function __construct(private CajaDineroService $dinero) {}

    public function index(Request $request)
    {
        $esAdmin = $this->esAdmin($request->user());
        $fondos  = $this->fondos()->where('activo', true)->orderBy('id')->get();
        $saldos  = $this->dinero->saldos($fondos->pluck('id')->all());
        $caja    = $this->dinero->cajaAbierta($request->user(), $this->sucursalId());

        return response()->json([
            'activo' => $fondos->isNotEmpty(), // hay cajas además de la principal
            'nombre_ventas' => $this->nombreVentas(),
            'ventas' => $caja ? ['caja_id' => $caja->id, 'saldo' => $this->dinero->resumenCaja($caja)['efectivo_esperado']] : null,
            'fondos' => $fondos->map(fn ($f) => [
                'id'         => $f->id,
                'nombre'     => $f->nombre,
                'activo'     => $f->activo,
                'solo_admin' => $f->solo_admin,
                'puede_sacar' => $esAdmin || ! $f->solo_admin,
                'saldo'      => $esAdmin || ! $f->solo_admin ? $saldos[$f->id] : null,
            ])->values(),
        ]);
    }

    /** La caja principal (con la que se vende) siempre existe: solo se le cambia el nombre. */
    public function renombrarPrincipal(Request $request)
    {
        $this->soloAdmin($request);
        $data = $request->validate(['nombre' => ['required', 'string', 'max:60']]);
        $sucursal = $this->sucursal();
        abort_unless($sucursal, 422, 'Elige una sucursal.');

        DB::transaction(function () use ($data, $sucursal) {
            Sucursal::whereKey($sucursal->id)->update(['nombre_caja_ventas' => trim($data['nombre'])]);
            $this->exigirNombresDistintos();
        });

        return $this->index($request);
    }

    public function store(Request $request)
    {
        $this->soloAdmin($request);
        $data = $request->validate([
            'nombre'        => ['required', 'string', 'max:60', $this->nombreUnico()],
            'solo_admin'    => ['sometimes', 'boolean'],
            'saldo_inicial' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ], ['nombre.unique' => 'Ya tienes una caja con ese nombre.']);
        abort_unless($this->sucursalId(), 422, 'Elige una sucursal.');

        return response()->json(DB::transaction(function () use ($data, $request) {
            $fondo = $this->crear($data, $request->user());
            $this->exigirNombresDistintos();

            return $fondo;
        }), 201);
    }

    public function update(Request $request, int $fondo)
    {
        $this->soloAdmin($request);
        $data = $request->validate([
            'nombre'     => ['sometimes', 'string', 'max:60', $this->nombreUnico()->ignore($fondo)],
            'solo_admin' => ['sometimes', 'boolean'],
        ], ['nombre.unique' => 'Ya tienes una caja con ese nombre.']);

        return DB::transaction(function () use ($data, $fondo) {
            $modelo = $this->fondos()->where('activo', true)->lockForUpdate()->findOrFail($fondo);
            $modelo->update($data);
            $this->exigirNombresDistintos();

            return response()->json($modelo);
        });
    }

    /** Sin movimientos se borra; con movimientos solo deja de verse, para no perder el historial. */
    public function destroy(Request $request, int $fondo)
    {
        $this->soloAdmin($request);

        return DB::transaction(function () use ($fondo) {
            $modelo = $this->fondos()->where('activo', true)->lockForUpdate()->findOrFail($fondo);
            $saldo = $this->dinero->saldos([$fondo])[$fondo];
            abort_if($saldo != 0, 422, "{$modelo->nombre} tiene $" . number_format($saldo, 2) . '. Pasa ese dinero a otra caja antes de eliminarla.');

            $conMovimientos = MovimientoCaja::where(fn ($q) => $q->where('origen_fondo_id', $fondo)->orWhere('destino_fondo_id', $fondo))->exists();
            $conMovimientos ? $modelo->update(['activo' => false]) : $modelo->delete();

            return response()->json(['message' => 'Caja eliminada']);
        });
    }

    /** Conteo físico de una caja (la principal se cuenta al cerrarla o entregarla). */
    public function contar(Request $request, int $fondo)
    {
        $data = $request->validate([
            'contado' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'nota'    => ['nullable', 'string', 'max:120'],
        ]);
        $modelo = $this->fondos()->where('activo', true)->findOrFail($fondo);
        abort_if($modelo->solo_admin && ! $this->esAdmin($request->user()), 403, "Solo el administrador puede contar {$modelo->nombre}.");

        return response()->json($this->dinero->contar($modelo, round((float) $data['contado'], 2), $data['nota'] ?? null, $request->user()));
    }

    public function movimientos(Request $request)
    {
        $request->validate(['caja' => ['nullable', 'string', 'max:20']]);
        $esAdmin = $this->esAdmin($request->user());

        $query = $this->applySucursalScope(MovimientoCaja::with([
            'origenFondo:id,nombre', 'destinoFondo:id,nombre', 'user:id,name', 'canceladoPor:id,name',
        ]))->latest()->latest('id');

        if (! $esAdmin) {
            // Los movimientos ajenos de una caja reservada dejarían ver cuánto tiene.
            $reservados = $this->fondos()->where('solo_admin', true)->pluck('id');
            $query->where(fn ($q) => $q->where('user_id', $request->user()->id)->orWhere(fn ($w) => $w
                ->where(fn ($o) => $o->whereNull('origen_fondo_id')->orWhereNotIn('origen_fondo_id', $reservados))
                ->where(fn ($d) => $d->whereNull('destino_fondo_id')->orWhereNotIn('destino_fondo_id', $reservados))));
        }

        if ($request->caja === 'ventas') {
            $query->where(fn ($q) => $q->whereNotNull('origen_caja_id')->orWhereNotNull('destino_caja_id'));
        } elseif ($request->filled('caja')) {
            $id = (int) $request->caja;
            $query->where(fn ($q) => $q->where('origen_fondo_id', $id)->orWhere('destino_fondo_id', $id));
        }

        $pagina = $query->paginate(min(100, max(1, $request->integer('per_page', 20))));
        $nombreVentas = $this->nombreVentas();
        $pagina->getCollection()->transform(fn (MovimientoCaja $m) => [
            'id'            => $m->id,
            'tipo'          => $m->tipo,
            'origen'        => $m->origen_caja_id ? $nombreVentas : $m->origenFondo?->nombre,
            'destino'       => $m->destino_caja_id ? $nombreVentas : $m->destinoFondo?->nombre,
            'monto'         => (float) $m->monto,
            'motivo'        => $m->motivo,
            'usuario'       => $m->user?->name,
            'created_at'    => $m->created_at,
            'cancelado_at'  => $m->cancelado_at,
            'cancelado_por' => $m->canceladoPor?->name,
        ]);

        return response()->json($pagina);
    }

    public function registrar(Request $request)
    {
        $data = $request->validate([
            'tipo'    => ['required', Rule::in(['traspaso', 'gasto', 'entrada'])],
            'origen'  => ['required_unless:tipo,entrada', 'nullable'],
            'destino' => ['required_unless:tipo,gasto', 'nullable'],
            'monto'   => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'motivo'  => ['required_unless:tipo,traspaso', 'nullable', 'string', 'max:255'],
        ], ['motivo.required_unless' => 'Escribe el motivo.']);
        abort_unless($this->fondos()->where('activo', true)->exists(), 422, 'Crea otra caja en Configuración → Cajas para mover dinero.');

        $origen  = $data['tipo'] === 'entrada' ? [] : $this->lado('origen', $data['origen'], $request->user());
        $destino = $data['tipo'] === 'gasto' ? [] : $this->lado('destino', $data['destino'], $request->user());
        abort_if($origen && $destino && $data['origen'] == $data['destino'], 422, 'Elige dos cajas distintas.');

        $mov = $this->dinero->registrar([
            'sucursal_id' => $this->sucursalId(),
            'tipo'        => $data['tipo'],
            'monto'       => round((float) $data['monto'], 2),
            'motivo'      => $data['motivo'] ?? null,
        ] + $origen + $destino, $request->user());

        return response()->json(['id' => $mov->id], 201);
    }

    public function cancelar(Request $request, int $movimiento)
    {
        $this->soloAdmin($request);
        $mov = $this->applySucursalScope(MovimientoCaja::query())->findOrFail($movimiento);
        abort_if(
            $mov->origen_fondo_id && FondoCaja::whereKey($mov->origen_fondo_id)->where('activo', false)->exists(),
            422,
            'La caja de donde salió ese dinero ya se eliminó.'
        );
        $this->dinero->cancelar($mov, $request->user());

        return response()->json(['message' => 'Movimiento cancelado']);
    }

    /** 'ventas' o id de fondo → columna e id. Valida que se pueda usar y, si es origen, sacar. */
    private function lado(string $lado, mixed $valor, User $user): array
    {
        if ($valor === 'ventas') {
            $caja = $this->dinero->cajaAbierta($user, $this->sucursalId());
            abort_unless($caja, 422, "Abre {$this->nombreVentas()} para mover su dinero.");

            return ["{$lado}_caja_id" => $caja->id];
        }

        $fondo = $this->fondos()->where('activo', true)->find((int) $valor);
        abort_unless($fondo, 422, 'Esa caja ya no está disponible.');
        abort_if($lado === 'origen' && $fondo->solo_admin && ! $this->esAdmin($user), 403, "Solo el administrador puede sacar dinero de {$fondo->nombre}.");

        return ["{$lado}_fondo_id" => $fondo->id];
    }

    private function crear(array $data, User $user): FondoCaja
    {
        $fondo = FondoCaja::create([
            'sucursal_id' => $this->sucursalId(),
            'nombre'      => trim($data['nombre']),
            'solo_admin'  => (bool) ($data['solo_admin'] ?? false),
        ]);
        if ((float) ($data['saldo_inicial'] ?? 0) > 0) {
            $this->dinero->registrar([
                'sucursal_id' => $this->sucursalId(), 'tipo' => 'inicial', 'motivo' => 'Dinero inicial',
                'destino_fondo_id' => $fondo->id, 'monto' => round((float) $data['saldo_inicial'], 2),
            ], $user);
        }

        return $fondo->refresh();
    }

    private function nombreVentas(): string
    {
        return $this->sucursal()?->nombre_caja_ventas ?: 'Caja principal';
    }

    /** Dentro de la transacción: si dos cajas en uso se llaman igual, se deshace el cambio. */
    private function exigirNombresDistintos(): void
    {
        $nombre = $this->nombreVentas();
        abort_if(
            $this->fondos()->where('activo', true)->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])->exists(),
            422,
            "Ya hay una caja llamada {$nombre}. Usa otro nombre."
        );
    }

    private function nombreUnico()
    {
        return Rule::unique('fondos_caja', 'nombre')->where('sucursal_id', $this->sucursalId())->where('activo', true);
    }

    private function fondos()
    {
        return FondoCaja::where('sucursal_id', $this->sucursalId());
    }

    private function sucursal(): ?Sucursal
    {
        return $this->sucursalId() ? Sucursal::find($this->sucursalId()) : null;
    }

    private function esAdmin(User $user): bool
    {
        return $user->hasRole('admin');
    }

    private function soloAdmin(Request $request): void
    {
        abort_unless($this->esAdmin($request->user()), 403, 'Solo el administrador puede hacer esto.');
    }
}
