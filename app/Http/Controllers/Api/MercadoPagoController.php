<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\MercadoPagoException;
use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Models\CobroTerminal;
use App\Models\MercadoPagoConfig;
use App\Models\MercadoPagoTerminal;
use App\Services\MercadoPagoService;
use App\Services\RegistrarVentaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class MercadoPagoController extends Controller
{
    use ScopesBySucursal;

    public function __construct(private MercadoPagoService $mp)
    {
    }

    // ── Configuración (solo admin: decide a qué cuenta cae el dinero) ─────────

    public function estado(Request $request)
    {
        $this->soloAdmin($request);
        $config = MercadoPagoConfig::first();
        $asignadas = MercadoPagoTerminal::get()->keyBy('terminal_id');
        $terminales = [];
        $error = null;

        if ($config) {
            try {
                $terminales = collect($this->mp->terminalesDeLaCuenta($config->empresa_id))->map(fn ($t) => [
                    'terminal_id'     => $t['id'],
                    'modo'            => $t['operating_mode'] ?? null,
                    'id'              => $asignadas[$t['id']]->id ?? null,
                    'nombre'          => $asignadas[$t['id']]->nombre ?? null,
                    'en_esta_sucursal' => isset($asignadas[$t['id']]) && (! $this->sucursalId() || (int) $asignadas[$t['id']]->sucursal_id === $this->sucursalId()),
                ])->values();
            } catch (MercadoPagoException $e) {
                $error = $e->getMessage();
            }
        }

        return response()->json([
            'disponible'   => MercadoPagoService::configurado(),
            'conectado'    => (bool) $config,
            'cuenta'       => $config?->mp_user_id,
            'vence'        => $config && ! $config->refresh_token ? $config->token_expires_at : null,
            'terminales'   => $terminales,
            'error'        => $error,
            'por_resolver' => $this->porResolver()->with('user:id,name')->limit(20)->get()->map(fn ($c) => $this->datos($c) + ['cajero' => $c->user?->name]),
        ]);
    }

    public function authUrl(Request $request)
    {
        $this->soloAdmin($request);

        return response()->json(['url' => $this->mp->authUrl($request->user())]);
    }

    public function connect(Request $request)
    {
        $this->soloAdmin($request);
        $data = $request->validate(['code' => ['required', 'string', 'max:500'], 'state' => ['required', 'string', 'max:100']]);
        $this->mp->conectar($request->user(), $data['code'], $data['state']);

        return response()->json(['conectado' => true]);
    }

    public function disconnect(Request $request)
    {
        $this->soloAdmin($request);
        $this->mp->desconectar();

        return response()->json(['conectado' => false]);
    }

    public function guardarTerminal(Request $request)
    {
        $this->soloAdmin($request);
        $data = $request->validate(['terminal_id' => ['required', 'string', 'max:120'], 'nombre' => ['required', 'string', 'max:60']]);

        return response()->json($this->mp->activarTerminal((int) app('tenant_id'), $this->sucursalId(), $data['terminal_id'], trim($data['nombre'])));
    }

    public function quitarTerminal(Request $request, int $id)
    {
        $this->soloAdmin($request);
        MercadoPagoTerminal::findOrFail($id)->delete();

        return response()->json(null, 204);
    }

    // ── Punto de venta ───────────────────────────────────────────────────────

    public function terminales()
    {
        return response()->json(MercadoPagoConfig::exists()
            ? $this->applySucursalScope(MercadoPagoTerminal::query())->orderBy('nombre')->get(['id', 'terminal_id', 'nombre'])
            : []);
    }

    public function cobrar(Request $request)
    {
        $data = $request->validate(RegistrarVentaService::reglas() + [
            'uuid'        => ['required', 'uuid'],
            'terminal_id' => ['required', 'string', 'max:120'],
        ]);
        $cobro = $this->mp->cobrar($request->user(), $this->sucursalId(), $data['uuid'], $data['terminal_id'], $data);
        $this->autorizar($request, $cobro);

        return response()->json($this->datos($cobro), 201);
    }

    /** Último cobro del cajero sin terminar: al recargar el POS se retoma. */
    public function pendiente(Request $request)
    {
        $cobro = CobroTerminal::where('user_id', $request->user()->id)
            ->where(fn ($q) => $q
                ->where(fn ($p) => $p->where('estado', 'pendiente')->where('created_at', '>', now()->subMinutes(30)))
                ->orWhere(fn ($p) => $p->where('estado', 'aprobado')->whereNull('venta_id')))
            ->latest('id')->first();

        return response()->json(['cobro' => $cobro ? $this->datos($cobro) : null]);
    }

    public function cobro(Request $request, string $uuid)
    {
        $cobro = $this->buscar($request, $uuid);
        $sinTerminar = $cobro->estado === 'pendiente' || ($cobro->estado === 'aprobado' && ! $cobro->venta_id && ! $cobro->error);

        // El webhook avisa al instante; esto es respaldo, sin pasar de una consulta cada 4 s.
        if ($sinTerminar && Cache::add("mp-consulta-{$cobro->id}", 1, 4)) {
            try {
                $this->mp->actualizar($cobro);
            } catch (MercadoPagoException) {
                // Sin respuesta: se queda pendiente y se vuelve a consultar.
            }
        }

        return response()->json($this->datos($cobro));
    }

    public function cancelar(Request $request, string $uuid)
    {
        return response()->json($this->datos($this->mp->cancelar($this->buscar($request, $uuid))));
    }

    public function reintentar(Request $request, string $uuid)
    {
        $cobro = $this->buscar($request, $uuid);
        $this->mp->reintentarVenta($cobro);

        return response()->json($this->datos($cobro));
    }

    public function devolver(Request $request, string $uuid)
    {
        $cobro = $this->buscar($request, $uuid);
        $this->mp->devolver($cobro, soloSinVenta: true);

        return response()->json($this->datos($cobro));
    }

    // ── Aviso de Mercado Pago ────────────────────────────────────────────────

    public function webhook(Request $request)
    {
        // PHP convierte `data.id` de la URL en `data_id`.
        $dataId = $request->query('data_id');
        if (! is_string($dataId) || ! MercadoPagoService::firmaValida($request->header('x-signature'), $request->header('x-request-id'), $dataId)) {
            return response()->json(['message' => 'Firma inválida'], 401);
        }

        // La firma cubre el id de la URL, no el cuerpo.
        if ($request->json('type') === 'order') {
            $referencia = $request->json('data.external_reference');
            $this->mp->procesarAviso((string) ($request->json('data.id') ?: $dataId), is_string($referencia) ? $referencia : null);
        }

        return response()->json(['ok' => true]);
    }

    // ── Apoyo ────────────────────────────────────────────────────────────────

    private function porResolver()
    {
        return CobroTerminal::where('estado', 'aprobado')->whereNull('venta_id')->whereNotNull('error')->latest('id');
    }

    private function buscar(Request $request, string $uuid): CobroTerminal
    {
        $cobro = CobroTerminal::where('uuid', $uuid)->firstOrFail();
        $this->autorizar($request, $cobro);

        return $cobro;
    }

    private function autorizar(Request $request, CobroTerminal $cobro): void
    {
        abort_unless($cobro->user_id === $request->user()->id || $request->user()->hasRole('admin'), 403, 'Este cobro es de otro cajero.');
    }

    private function soloAdmin(Request $request): void
    {
        abort_unless($request->user()->hasRole('admin'), 403, 'Solo el administrador puede configurar Mercado Pago.');
    }

    private function datos(CobroTerminal $cobro): array
    {
        $venta = $cobro->venta_id ? $cobro->venta()->with('pagos')->first() : null;

        return [
            'uuid'       => $cobro->uuid,
            'estado'     => $cobro->estado,
            'detalle'    => $cobro->detalle,
            'monto'      => (float) $cobro->monto,
            'error'      => $cobro->error,
            'created_at' => $cobro->created_at,
            'venta'      => $venta,
        ];
    }
}
