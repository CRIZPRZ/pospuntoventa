<?php

namespace App\Services;

use App\Models\Producto;
use App\Support\Fechas;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Detector de fugas: dónde se puede estar yendo dinero. Son señales para revisar, no acusaciones.
 *
 * Personas: cancelaciones, devoluciones y descuentos a mano se comparan con el resto del equipo; los
 * faltantes de caja, no. Productos: vendidos abajo del costo, costo que subió sin subir el precio y
 * faltantes de inventario.
 */
class FugasService
{
    /** Con menos ventas que estas no hay con qué comparar a una persona (ni al resto del equipo). */
    private const MIN_VENTAS = 20;

    /** Una venta cancelada después de estos minutos: lo normal es que el cliente ya no esté. */
    private const MINUTOS_TARDE = 60;

    /** Diferencias de caja menores a esto son cambio mal dado, no se cuentan. */
    private const TOLERANCIA_CAJA = 10;

    /** El costo se compara contra el de hace estos días, sin importar el periodo elegido. */
    private const DIAS_COSTO = 90;

    /** Bajas de existencia que no son pérdida (motivos de `motivosAjuste.js` en el frontend). */
    private const NO_ES_PERDIDA = ['Compra', 'Error de captura', 'Regalo / muestra'];

    private const MAX_DETALLE = 50;

    public function analizar(int $empresaId, ?int $sucursalId, int $dias): array
    {
        // El día de hoy cuenta: 7 días = hoy y los 6 anteriores.
        $desde = Fechas::haceDias($dias - 1);
        $personas = $this->personas($empresaId, $sucursalId, $desde);
        $bajoCosto = $this->bajoCosto($empresaId, $sucursalId, $desde);
        $costoSubio = $this->costoSubio($empresaId, $sucursalId);
        $inventario = $this->inventario($empresaId, $sucursalId, $desde);
        $faltantes = $personas->flatMap(fn ($p) => $p['senales'])->where('tipo', 'faltantes')->sum('monto');

        return [
            'dias'        => $dias,
            'ventas'      => $this->ventas($empresaId, $sucursalId)->whereNull('v.devolucion_de_id')->where('v.created_at', '>=', $desde)->count(),
            // Dinero que ya se fue. Cancelaciones, devoluciones y descuentos no suman: pueden ser normales.
            'perdido'     => round($faltantes + $bajoCosto['total'] + $inventario['total'], 2),
            'por_revisar' => $personas->sum(fn ($p) => count($p['senales']))
                + collect([$bajoCosto, $costoSubio, $inventario])->filter(fn ($s) => count($s['productos']) > 0)->count(),
            'personas'    => $personas,
            'bajo_costo'  => $bajoCosto,
            'costo_subio' => $costoSubio,
            'inventario'  => $inventario,
        ];
    }

    private function personas(int $empresaId, ?int $sucursalId, CarbonInterface $desde): Collection
    {
        $vendio = $this->ventas($empresaId, $sucursalId)->whereNull('v.devolucion_de_id')->where('v.created_at', '>=', $desde)
            ->groupBy('v.user_id')->selectRaw("v.user_id, COUNT(*) ventas, SUM(CASE WHEN v.estado = 'cancelada' THEN 0 ELSE v.total END) monto")->get()->keyBy('user_id');

        // De quien hizo la venta, no de quien la canceló: un encargado puede cancelar las de todos.
        $canceladas = $this->ventas($empresaId, $sucursalId)->where('v.estado', 'cancelada')->where('v.cancelada_at', '>=', $desde)
            ->leftJoin('users as u', 'u.id', '=', 'v.cancelada_por')->orderByDesc('v.cancelada_at')
            ->get(['v.id', 'v.folio', 'v.user_id', 'v.total', 'v.created_at', 'v.capturada_at', 'v.cancelada_at', 'v.cancelada_por', 'u.name as quien'])
            ->map(fn ($v) => [
                'user_id' => $v->user_id, 'folio' => $v->folio, 'monto' => (float) $v->total, 'fecha' => Carbon::parse($v->cancelada_at)->toIso8601String(),
                'minutos' => (int) max(0, Carbon::parse($v->capturada_at ?? $v->created_at)->diffInMinutes(Carbon::parse($v->cancelada_at))),
                'quien' => $v->quien, 'propia' => $v->cancelada_por === $v->user_id,
            ])->groupBy('user_id');

        $devoluciones = $this->ventas($empresaId, $sucursalId)->whereNotNull('v.devolucion_de_id')->where('v.created_at', '>=', $desde)
            ->join('ventas as o', 'o.id', '=', 'v.devolucion_de_id')->orderByDesc('v.created_at')
            ->get(['v.user_id', 'v.folio', 'v.total', 'v.created_at', 'v.notas', 'o.folio as original'])
            ->map(fn ($v) => ['user_id' => $v->user_id, 'folio' => $v->folio, 'monto' => abs((float) $v->total), 'fecha' => Carbon::parse($v->created_at)->toIso8601String(), 'nota' => $v->notas, 'original' => $v->original])
            ->groupBy('user_id');

        // Con promoción no es a mano: el nombre queda en la partida aunque la promoción se borre.
        $descuentos = $this->ventas($empresaId, $sucursalId)->whereNull('v.devolucion_de_id')->where('v.estado', '!=', 'cancelada')->where('v.created_at', '>=', $desde)
            ->join('venta_items as i', 'i.venta_id', '=', 'v.id')->where('i.descuento', '>', 0)->whereNull('i.promocion')
            ->groupBy('v.id', 'v.user_id', 'v.folio', 'v.created_at')->orderByDesc('monto')
            ->selectRaw('v.user_id, v.folio, v.created_at, SUM(i.descuento) monto')->get()
            ->map(fn ($v) => ['user_id' => $v->user_id, 'folio' => $v->folio, 'monto' => round((float) $v->monto, 2), 'fecha' => Carbon::parse($v->created_at)->toIso8601String()])
            ->groupBy('user_id');

        $turnos = DB::table('cajas as c')->where('c.empresa_id', $empresaId)->when($sucursalId, fn ($q) => $q->where('c.sucursal_id', $sucursalId))
            ->where('c.estado', 'cerrada')->where('c.cerrada_at', '>=', $desde)->whereRaw('ABS(c.diferencia) >= ?', [self::TOLERANCIA_CAJA])
            ->leftJoin('users as u', 'u.id', '=', 'c.cerrada_por')->orderByDesc('c.cerrada_at')
            ->get(['c.user_id', 'c.cerrada_at', 'c.diferencia', 'c.cerrada_por', 'u.name as quien'])
            ->map(fn ($t) => ['user_id' => $t->user_id, 'monto' => (float) $t->diferencia, 'fecha' => Carbon::parse($t->cerrada_at)->toIso8601String(), 'quien' => $t->cerrada_por === $t->user_id ? null : $t->quien])
            ->groupBy('user_id');

        $ids = $vendio->keys()->merge($canceladas->keys())->merge($turnos->keys())->unique();
        $nombres = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');

        return $ids->map(function ($id) use ($vendio, $canceladas, $devoluciones, $descuentos, $turnos, $nombres) {
            $senales = array_filter([
                $this->cancelaciones($id, $canceladas, $vendio),
                $this->comparada('devoluciones', $id, $devoluciones, $vendio),
                $this->descuentos($id, $descuentos, $vendio),
                $this->faltantes($turnos[$id] ?? collect()),
            ]);

            return ['id' => $id, 'nombre' => $nombres[$id] ?? 'Usuario eliminado', 'ventas' => (int) ($vendio[$id]->ventas ?? 0), 'senales' => array_values($senales)];
        })->filter(fn ($p) => $p['senales'])->sortByDesc(fn ($p) => [count($p['senales']), array_sum(array_column($p['senales'], 'monto'))])->values();
    }

    private function cancelaciones(int $id, Collection $canceladas, Collection $vendio): ?array
    {
        $suyas = $canceladas[$id] ?? collect();
        $tarde = $suyas->where('minutos', '>', self::MINUTOS_TARDE)->count();
        $senal = $this->comparada('cancelaciones', $id, $canceladas, $vendio, $tarde >= 3);

        return $senal ? $senal + ['tarde' => $tarde, 'propias' => $suyas->where('propia', true)->count()] : null;
    }

    /** Señal si le pasa 3 veces o más, en 3% de sus ventas (5% si no hay con quién comparar) y el doble que a los demás. */
    private function comparada(string $tipo, int $id, Collection $porUsuario, Collection $vendio, bool $forzar = false): ?array
    {
        $suyas = $porUsuario[$id] ?? collect();
        $ventas = (int) ($vendio[$id]->ventas ?? 0);
        $veces = $suyas->count();
        $otrosVentas = $vendio->except($id)->sum('ventas');
        $equipo = $otrosVentas >= self::MIN_VENTAS ? $porUsuario->except($id)->flatten(1)->count() / $otrosVentas * 100 : null;
        $tasa = $ventas ? $veces / $ventas * 100 : 0;
        if (! $forzar && ($veces < 3 || $ventas < self::MIN_VENTAS || ! $this->seSale($tasa, $equipo, 3, 5))) {
            return null;
        }

        return $this->senal($tipo, $suyas, $ventas ? $tasa : null, $equipo);
    }

    /** Igual, pero con cuánto dinero descontó de lo que vendió. */
    private function descuentos(int $id, Collection $descuentos, Collection $vendio): ?array
    {
        $suyos = $descuentos[$id] ?? collect();
        $porcentaje = fn (float $monto, float $vendido) => $monto + $vendido > 0 ? $monto / ($vendido + $monto) * 100 : 0;
        $otros = $vendio->except($id);
        $equipo = $otros->sum('ventas') >= self::MIN_VENTAS ? $porcentaje($descuentos->except($id)->flatten(1)->sum('monto'), (float) $otros->sum('monto')) : null;
        $monto = $suyos->sum('monto');
        $tasa = $porcentaje($monto, (float) ($vendio[$id]->monto ?? 0));
        if ($suyos->count() < 3 || $monto < 100 || ($vendio[$id]->ventas ?? 0) < self::MIN_VENTAS || ! $this->seSale($tasa, $equipo, 2, 5)) {
            return null;
        }

        return $this->senal('descuentos', $suyos, $tasa, $equipo);
    }

    private function faltantes(Collection $turnos): ?array
    {
        $faltan = $turnos->where('monto', '<', 0)->map(fn ($t) => ['monto' => -$t['monto']] + $t);
        $monto = $faltan->sum('monto');
        if ($monto < 200 && ($faltan->count() < 2 || $monto < 50)) {
            return null;
        }
        $sobran = $turnos->where('monto', '>', 0);

        return $this->senal('faltantes', $faltan, null, null) + ['sobrante' => round($sobran->sum('monto'), 2), 'sobrantes' => $sobran->count()];
    }

    private function seSale(float $tasa, ?float $equipo, float $minimo, float $minimoSolo): bool
    {
        return $equipo === null ? $tasa >= $minimoSolo : $tasa >= $minimo && $tasa >= 2 * $equipo;
    }

    private function senal(string $tipo, Collection $casos, ?float $tasa, ?float $equipo): array
    {
        return [
            'tipo' => $tipo, 'veces' => $casos->count(), 'monto' => round($casos->sum('monto'), 2),
            'porcentaje' => $tasa === null ? null : round($tasa, 1), 'equipo' => $equipo === null ? null : round($equipo, 1),
            'casos' => $casos->take(self::MAX_DETALLE)->map(fn ($c) => collect($c)->except('user_id')->all())->values(),
        ];
    }

    /** Lo que se cobró por menos de lo que costó, y lo que hoy tiene el precio abajo del costo. */
    private function bajoCosto(int $empresaId, ?int $sucursalId, CarbonInterface $desde): array
    {
        // Las devoluciones van en negativo con el mismo precio por pieza: se restan solas.
        $vendidos = $this->ventas($empresaId, $sucursalId)->where('v.estado', '!=', 'cancelada')->where('v.created_at', '>=', $desde)
            ->join('venta_items as i', 'i.venta_id', '=', 'v.id')->join('productos as p', 'p.id', '=', 'i.producto_id')
            ->where('i.costo_unitario', '>', 0)->where('i.cantidad', '!=', 0)->whereRaw('i.subtotal * 1.0 / i.cantidad < i.costo_unitario - 0.01')
            ->groupBy('p.id', 'p.nombre', 'p.precio', 'p.precio_compra', 'p.es_kit')
            ->selectRaw('p.id, p.nombre, p.precio, p.precio_compra, p.es_kit, SUM(i.cantidad) piezas, SUM(i.costo_unitario * i.cantidad - i.subtotal) perdido,
                SUM(CASE WHEN i.promocion IS NOT NULL THEN 1 ELSE 0 END) con_promocion, SUM(CASE WHEN i.promocion IS NULL AND i.descuento > 0 THEN 1 ELSE 0 END) con_descuento')
            ->get()->filter(fn ($p) => $p->piezas > 0 && round($p->perdido, 2) > 0)->map(function ($p) {
                // En la BD un kit no tiene costo propio.
                $precioBajo = ! $p->es_kit && $p->precio < $p->precio_compra;

                return [
                    'id' => $p->id, 'nombre' => $p->nombre, 'precio' => (float) $p->precio, 'costo' => $p->es_kit ? null : (float) $p->precio_compra,
                    'piezas' => (int) $p->piezas, 'perdido' => round((float) $p->perdido, 2),
                    'motivo' => $precioBajo ? 'precio' : ($p->con_promocion > 0 ? 'promocion' : ($p->con_descuento > 0 ? 'descuento' : 'otro')),
                ];
            });
        $enRiesgo = $this->catalogo($sucursalId)->where('stock', '>', 0)->where('precio', '>', 0)->whereColumn('precio', '<', 'precio_compra')
            ->whereNotIn('id', $vendidos->pluck('id'))->get(['id', 'nombre', 'precio', 'precio_compra'])
            ->map(fn ($p) => ['id' => $p->id, 'nombre' => $p->nombre, 'precio' => (float) $p->precio, 'costo' => (float) $p->precio_compra, 'piezas' => 0, 'perdido' => 0.0, 'motivo' => 'precio']);

        return $this->lista(collect($vendidos->all())->concat($enRiesgo->all()), 'perdido');
    }

    /**
     * Productos que hoy dejan menos ganancia por pieza que antes porque subió su costo. El costo y el precio
     * de antes salen de las ventas (cada partida guarda los suyos), así hay historial desde el primer día.
     */
    private function costoSubio(int $empresaId, ?int $sucursalId): array
    {
        $antes = [];
        // Por fecha de captura: una venta de días anteriores guarda el costo que había al capturarla.
        foreach ($this->ventas($empresaId, $sucursalId)->where('v.estado', '!=', 'cancelada')->whereNull('v.devolucion_de_id')
            ->join('venta_items as i', 'i.venta_id', '=', 'v.id')->whereNotNull('i.producto_id')->whereNull('i.componentes')->where('i.costo_unitario', '>', 0)
            ->where('i.created_at', '>=', Fechas::haceDias(self::DIAS_COSTO))->groupBy('i.producto_id', 'i.costo_unitario')
            // El mayor precio con ese costo: los de mayoreo son menores.
            ->selectRaw('i.producto_id, i.costo_unitario costo, MAX(i.precio_unitario) precio, MIN(i.created_at) desde')->orderBy('desde')->get() as $f) {
            $antes[$f->producto_id] ??= $f;
        }
        $piezas = $this->ventas($empresaId, $sucursalId)->where('v.estado', '!=', 'cancelada')->where('v.created_at', '>=', Fechas::haceDias(30))
            ->join('venta_items as i', 'i.venta_id', '=', 'v.id')->whereNotNull('i.producto_id')->groupBy('i.producto_id')
            ->selectRaw('i.producto_id, SUM(i.cantidad) piezas')->pluck('piezas', 'producto_id');

        // Con el precio abajo del costo ya sale en la otra lista. En trozos: SQLite y MySQL limitan los parámetros.
        $productos = collect(array_keys($antes))->chunk(1000)->flatMap(fn ($ids) => $this->catalogo($sucursalId)->whereIn('id', $ids)
            ->whereColumn('precio', '>=', 'precio_compra')->get(['id', 'nombre', 'precio', 'precio_compra'])->all());

        return $this->lista($productos->map(function ($p) use ($antes, $piezas) {
            [$costo, $precio] = [(float) $p->precio_compra, (float) $p->precio];
            [$costoAntes, $precioAntes] = [(float) $antes[$p->id]->costo, (float) $antes[$p->id]->precio];
            $menos = round(($precioAntes - $costoAntes) - ($precio - $costo), 2);
            if ($costo <= $costoAntes + 0.01 || $menos <= 0.01) {
                return null;
            }
            $vendidas = max(0, (int) ($piezas[$p->id] ?? 0));

            return [
                'id' => $p->id, 'nombre' => $p->nombre, 'precio' => $precio, 'precio_antes' => $precioAntes, 'costo' => $costo, 'costo_antes' => $costoAntes,
                'menos_por_pieza' => $menos, 'piezas' => $vendidas, 'al_mes' => round($menos * $vendidas, 2),
                // Para ganar el mismo porcentaje que antes, redondeado al peso.
                'sugerido' => (float) ceil(round($costo * $precioAntes / $costoAntes, 2)),
            ];
        })->filter(), 'al_mes');
    }

    /** Existencias que se bajaron a mano (conteo, merma, robo…), menos lo que otro conteo encontró de más. */
    private function inventario(int $empresaId, ?int $sucursalId, CarbonInterface $desde): array
    {
        $movs = DB::table('inventario_movimientos as m')->join('productos as p', 'p.id', '=', 'm.producto_id')->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.empresa_id', $empresaId)->when($sucursalId, fn ($q) => $q->where('m.sucursal_id', $sucursalId))
            ->where('m.tipo', 'ajuste')->where('m.created_at', '>=', $desde)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('m.cantidad', '<', 0)->where(fn ($n) => $n->whereNull('m.nota')->orWhereNotIn('m.nota', self::NO_ES_PERDIDA)))
                ->orWhere(fn ($w) => $w->where('m.cantidad', '>', 0)->where('m.nota', 'Conteo físico')))
            ->selectRaw('p.id, p.nombre, m.cantidad, COALESCE(m.costo_unitario, p.precio_compra, 0) costo, m.nota, u.name quien')->get();

        return $this->lista($movs->groupBy('id')->map(function (Collection $g) {
            $bajas = $g->where('cantidad', '<', 0);

            return [
                'id' => $g[0]->id, 'nombre' => $g[0]->nombre, 'piezas' => -1 * (int) $g->sum('cantidad'), 'veces' => $bajas->count(),
                'perdido' => round(-1 * $g->sum(fn ($m) => $m->cantidad * (float) $m->costo), 2),
                'motivos' => $bajas->pluck('nota')->map(fn ($n) => $n ?: 'Sin motivo')->unique()->values(),
                'quien' => $bajas->pluck('quien')->filter()->unique()->values(),
            ];
        })->filter(fn ($p) => $p['piezas'] > 0), 'perdido');
    }

    private function lista(Collection $productos, string $monto): array
    {
        return ['total' => round($productos->sum($monto), 2), 'productos' => $productos->sortBy([[$monto, 'desc'], ['nombre', 'asc']])->values()];
    }

    private function catalogo(?int $sucursalId)
    {
        return Producto::where('activo', true)->where('es_kit', false)->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId));
    }

    private function ventas(int $empresaId, ?int $sucursalId): Builder
    {
        return DB::table('ventas as v')->where('v.empresa_id', $empresaId)->whereNull('v.deleted_at')
            ->when($sucursalId, fn ($q) => $q->where('v.sucursal_id', $sucursalId));
    }
}
