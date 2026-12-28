<?php

namespace App\Services;

use App\Models\ApartadoDinero;
use App\Models\PagoProveedor;
use App\Models\RepartoDinero;
use App\Models\RepartoDineroItem;
use App\Models\Venta;
use App\Support\Fechas;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reparte lo vendido en un periodo entre los apartados, por prioridad:
 * cada apartado pide su porcentaje de lo vendido o su monto fijo; si ya no
 * alcanza, recibe lo que queda y los de menor prioridad se quedan cortos.
 * Una deuda nunca pide más de lo que le falta. Lo que sobra queda "libre".
 *
 * Un monto fijo con frecuencia (semanal/mensual/bimestral) se junta poco a poco:
 * al terminar el periodo repartido debería llevar la parte proporcional de los
 * días transcurridos del ciclo; pide lo que falta para eso (se pone al corriente
 * si se saltaron repartos) y nunca más de lo que le falta al ciclo.
 */
class RepartoDineroService
{
    /** Ventas no canceladas del periodo (días del negocio). */
    public function vendido(string $desde, string $hasta, ?int $sucursalId): array
    {
        $q = Venta::query()->where('estado', '!=', 'cancelada')
            ->whereBetween('created_at', [Fechas::inicioDia($desde), Fechas::finDia($hasta)])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId));

        // Por método desde `pagos` (fuente canónica, igual que Cortes; soporta pagos mixtos).
        $porMetodo = DB::table('pagos')->whereIn('venta_id', (clone $q)->select('id'))
            ->selectRaw('metodo, SUM(monto) as total')->groupBy('metodo')->pluck('total', 'metodo');

        // Pagos a proveedores del periodo: ese dinero ya se gastó, no se puede repartir.
        $proveedores = DB::getSchemaBuilder()->hasTable('pagos_proveedores')
            ? round((float) PagoProveedor::query()
                ->whereBetween('created_at', [Fechas::inicioDia($desde), Fechas::finDia($hasta)])
                ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
                ->sum('monto'), 2)
            : 0.0;
        $total = round((float) (clone $q)->sum('total'), 2);

        return [
            'total'    => $total,
            'pagos_proveedores' => $proveedores,
            'disponible' => round(max(0, $total - $proveedores), 2),
            'ventas'   => (clone $q)->whereNull('devolucion_de_id')->count(),
            'efectivo' => round((float) ($porMetodo['efectivo'] ?? 0), 2),
            'tarjeta'  => round((float) ($porMetodo['tarjeta'] ?? 0), 2),
            'credito'  => round((float) ($porMetodo['credito'] ?? 0), 2),
            'anticipo' => round((float) ($porMetodo['anticipo'] ?? 0), 2),
        ];
    }

    /** Inicio y fin del ciclo (semana lun–dom, mes, o bimestre ene–feb, mar–abr…) que contiene $fecha. */
    public static function ciclo(string $frecuencia, string $fecha): ?array
    {
        $d = Carbon::parse($fecha);

        return match ($frecuencia) {
            'semanal'   => [$d->copy()->startOfWeek(Carbon::MONDAY), $d->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay()],
            'mensual'   => [$d->copy()->startOfMonth(), $d->copy()->endOfMonth()->startOfDay()],
            'bimestral' => (function () use ($d) {
                $ini = $d->copy()->startOfMonth()->month($d->month % 2 === 0 ? $d->month - 1 : $d->month);
                return [$ini, $ini->copy()->addMonth()->endOfMonth()->startOfDay()];
            })(),
            default     => null,
        };
    }

    /** Lo repartido a cada apartado en repartos cuyo `hasta` cae dentro del ciclo. */
    private function juntadoEnCiclo(int $apartadoId, Carbon $ini, Carbon $fin, ?int $excluirRepartoId = null): float
    {
        return round((float) RepartoDineroItem::query()->where('apartado_id', $apartadoId)
            ->whereIn('reparto_id', RepartoDinero::query()->select('id')
                ->whereBetween('hasta', [$ini->toDateString(), $fin->toDateString()])
                ->when($excluirRepartoId, fn ($q) => $q->where('id', '!=', $excluirRepartoId)))
            ->sum('monto'), 2);
    }

    /** Estado del ciclo de un apartado fijo con frecuencia, a la fecha dada. */
    private function estadoCiclo(array $a, string $fecha): ?array
    {
        if ($a['regla'] !== 'fijo' || !($c = self::ciclo($a['frecuencia'] ?? 'reparto', $fecha))) {
            return null;
        }
        [$ini, $fin] = $c;
        $juntado = $this->juntadoEnCiclo($a['id'], $ini, $fin);

        return [
            'desde' => $ini->toDateString(), 'hasta' => $fin->toDateString(),
            'juntado' => $juntado, 'falta' => max(0, round($a['valor'] - $juntado, 2)),
            'dias' => (int) $ini->diffInDays($fin) + 1,
        ];
    }

    /** Apartados con lo que llevan pagado/juntado. */
    public function apartados(bool $soloActivos = false): Collection
    {
        $pagado = RepartoDineroItem::query()
            ->whereIn('reparto_id', RepartoDinero::query()->select('id'))
            ->selectRaw('apartado_id, SUM(monto) as total, COUNT(*) as veces')
            ->groupBy('apartado_id')->get()->keyBy('apartado_id');

        return ApartadoDinero::query()
            ->when($soloActivos, fn ($q) => $q->where('activo', true))
            ->orderBy('prioridad')->orderBy('id')->get()
            ->map(function (ApartadoDinero $a) use ($pagado) {
                $total = round((float) ($pagado[$a->id]->total ?? 0), 2);
                $veces = (int) ($pagado[$a->id]->veces ?? 0);
                $falta = $a->tipo === 'deuda' && $a->meta ? max(0, round($a->meta - $total, 2)) : null;
                // Al ritmo promedio de los repartos hechos, cuántos faltan para liquidar.
                $promedio = $veces ? $total / $veces : 0;

                $fila = $a->toArray();

                $ciclo = $this->estadoCiclo($fila, Fechas::hoy());
                // El ciclo pasado, para que al empezar uno nuevo no parezca que lo repartido se perdió.
                $anterior = $ciclo && $total > 0
                    ? $this->estadoCiclo($fila, Carbon::parse($ciclo['desde'])->subDay()->toDateString())
                    : null;

                return $fila + [
                    'ciclo'           => $ciclo,
                    'ciclo_anterior'  => $anterior,
                    'acumulado'       => $total,
                    'falta'           => $falta,
                    'liquidada'       => $falta === 0.0,
                    'repartos_faltan' => $falta && $promedio > 0 ? (int) ceil($falta / $promedio) : null,
                ];
            });
    }

    /** @return array{vendido: array, items: array, libre: float, traslape: ?array} */
    public function sugerir(string $desde, string $hasta, ?int $sucursalId): array
    {
        $vendido = $this->vendido($desde, $hasta, $sucursalId);
        $queda = $vendido['disponible'];
        $items = [];

        foreach ($this->apartados(true) as $a) {
            $pide = $a['regla'] === 'porcentaje' ? round($vendido['total'] * $a['valor'] / 100, 2) : $a['valor'];
            $ciclo = $this->estadoCiclo($a, $hasta);
            if ($ciclo) {
                // Lo que debería llevar juntado al terminar este periodo, al ritmo del ciclo.
                $transcurridos = (int) Carbon::parse($ciclo['desde'])->diffInDays(Carbon::parse($hasta)) + 1;
                $esperado = round($a['valor'] * min(1, $transcurridos / $ciclo['dias']), 2);
                $pide = round(max(0, min($ciclo['falta'], $esperado - $ciclo['juntado'])), 2);
            }
            if ($a['falta'] !== null) {
                $pide = min($pide, $a['falta']);
            }
            $monto = round(max(0, min($pide, $queda)), 2);
            $queda = round($queda - $monto, 2);
            $items[] = ['apartado_id' => $a['id'], 'nombre' => $a['nombre'], 'tipo' => $a['tipo'], 'pide' => $pide, 'monto' => $monto, 'corto' => $monto < $pide, 'ciclo' => $ciclo];
        }

        return [
            'vendido' => $vendido, 'items' => $items, 'libre' => $queda,
            'meta' => app(MetaVentaService::class)->metaPeriodo($desde, $hasta),
            'traslape' => $this->traslape($desde, $hasta, $sucursalId),
        ];
    }

    public function registrar(array $data, ?int $sucursalId, ?int $userId): RepartoDinero
    {
        return DB::transaction(function () use ($data, $sucursalId, $userId) {
            // Bloquea los repartos de la sucursal: dos personas no pueden repartir el mismo periodo a la vez.
            RepartoDinero::query()->where('sucursal_id', $sucursalId)->lockForUpdate()->get(['id']);

            if ($t = $this->traslape($data['desde'], $data['hasta'], $sucursalId)) {
                throw ValidationException::withMessages(['desde' => "Ya repartiste lo vendido del {$t['desde']} al {$t['hasta']}. Elige otras fechas o elimina ese reparto."]);
            }

            $periodo = $this->vendido($data['desde'], $data['hasta'], $sucursalId);
            $vendido = $periodo['total'];
            $items = collect($data['items'])->map(fn ($i) => ['apartado_id' => (int) $i['apartado_id'], 'monto' => round((float) $i['monto'], 2)])
                ->filter(fn ($i) => $i['monto'] > 0)->values();
            $repartido = round($items->sum('monto'), 2);

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Pon al menos un monto mayor a cero.']);
            }
            if ($items->pluck('apartado_id')->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages(['items' => 'Un apartado aparece dos veces.']);
            }
            if ($repartido > $periodo['disponible'] + 0.001) {
                throw ValidationException::withMessages(['items' => 'Estás repartiendo $' . number_format($repartido, 2) . ' y en esas fechas quedan $' . number_format($periodo['disponible'], 2) . ' para repartir (vendido menos pagos a proveedores).']);
            }

            $apartados = $this->apartados()->keyBy('id');
            foreach ($items as $i) {
                $a = $apartados[$i['apartado_id']] ?? null;
                if (!$a) {
                    throw ValidationException::withMessages(['items' => 'Uno de los apartados ya no existe.']);
                }
                if ($a['falta'] !== null && $i['monto'] > $a['falta'] + 0.001) {
                    throw ValidationException::withMessages(['items' => "A {$a['nombre']} solo le faltan $" . number_format($a['falta'], 2) . '.']);
                }
            }

            $reparto = RepartoDinero::create([
                'sucursal_id' => $sucursalId, 'desde' => $data['desde'], 'hasta' => $data['hasta'],
                'vendido' => $vendido, 'repartido' => $repartido, 'nota' => $data['nota'] ?? null, 'user_id' => $userId,
            ]);
            $reparto->items()->createMany($items->all());

            return $reparto->load('items.apartado:id,nombre,tipo');
        });
    }

    /** Reparto ya hecho cuyas fechas se cruzan con las pedidas. */
    private function traslape(string $desde, string $hasta, ?int $sucursalId): ?array
    {
        $r = RepartoDinero::query()->where('sucursal_id', $sucursalId)
            ->whereDate('desde', '<=', $hasta)->whereDate('hasta', '>=', $desde)->orderBy('desde')->first();

        return $r ? ['id' => $r->id, 'desde' => $r->desde->format('d/m/Y'), 'hasta' => $r->hasta->format('d/m/Y')] : null;
    }
}
