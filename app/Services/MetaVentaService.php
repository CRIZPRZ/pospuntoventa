<?php

namespace App\Services;

use App\Http\Controllers\Api\ConfiguracionController;
use App\Models\Venta;
use App\Support\Fechas;
use Carbon\Carbon;

/**
 * Metas de venta de la sucursal (config.pos.meta_diaria / meta_semanal; vacío o 0 = sin meta).
 * La semana va de lunes a domingo, en la zona del negocio. Se compara contra lo vendido
 * sin canceladas, igual que el reparto de dinero.
 */
class MetaVentaService
{
    public function metas(): array
    {
        $pos = app(ConfiguracionController::class)->mergedConfig()['pos'] ?? [];

        return [
            'diaria'  => (float) ($pos['meta_diaria'] ?? 0) ?: null,
            'semanal' => (float) ($pos['meta_semanal'] ?? 0) ?: null,
        ];
    }

    public function avance(?int $sucursalId): array
    {
        $metas = $this->metas();
        $hoy = Fechas::hoy();
        $lunes = Carbon::parse($hoy, Fechas::tz())->startOfWeek(Carbon::MONDAY)->toDateString();
        $domingo = Carbon::parse($lunes)->addDays(6)->toDateString();

        return [
            'diaria'  => $metas['diaria'] ? $this->linea($metas['diaria'], $this->vendido($hoy, $hoy, $sucursalId)) + ['desde' => $hoy, 'hasta' => $hoy] : null,
            'semanal' => $metas['semanal'] ? $this->linea($metas['semanal'], $this->vendido($lunes, $hoy, $sucursalId)) + ['desde' => $lunes, 'hasta' => $domingo] : null,
        ];
    }

    /**
     * Meta que corresponde a un periodo: la semanal si son 7 días; si no, la diaria por
     * cada día; sin meta diaria, la semanal proporcional a los días. null = sin metas.
     */
    public function metaPeriodo(string $desde, string $hasta): ?float
    {
        return $this->calculo($desde, $hasta)['meta'] ?? null;
    }

    /** La meta y de dónde sale: `base` (semanal|diaria|proporcional), `monto_base` y `dias`, para explicarla en pantalla. */
    private function calculo(string $desde, string $hasta): ?array
    {
        $metas = $this->metas();
        $dias = (int) Carbon::parse($desde)->diffInDays(Carbon::parse($hasta)) + 1;
        if ($dias === 7 && $metas['semanal']) {
            return ['meta' => $metas['semanal'], 'base' => 'semanal', 'monto_base' => $metas['semanal'], 'dias' => $dias];
        }
        if ($metas['diaria']) {
            return ['meta' => round($metas['diaria'] * $dias, 2), 'base' => 'diaria', 'monto_base' => $metas['diaria'], 'dias' => $dias];
        }

        return $metas['semanal']
            ? ['meta' => round($metas['semanal'] * $dias / 7, 2), 'base' => 'proporcional', 'monto_base' => $metas['semanal'], 'dias' => $dias]
            : null;
    }

    /** Avance de lo vendido en un periodo contra su meta, o null si no hay metas. */
    public function periodo(string $desde, string $hasta, float $vendido): ?array
    {
        $calculo = $this->calculo($desde, $hasta);

        return $calculo ? $this->linea($calculo['meta'], $vendido) + $calculo + ['desde' => $desde, 'hasta' => $hasta] : null;
    }

    public function vendido(string $desde, string $hasta, ?int $sucursalId): float
    {
        return round((float) Venta::query()->where('estado', '!=', 'cancelada')
            ->whereBetween('created_at', [Fechas::inicioDia($desde), Fechas::finDia($hasta)])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->sum('total'), 2);
    }

    private function linea(float $meta, float $vendido): array
    {
        return [
            'meta'       => $meta,
            'vendido'    => $vendido,
            'falta'      => max(0, round($meta - $vendido, 2)),
            'porcentaje' => (int) min(999, floor($vendido * 100 / $meta)),
            'cumplida'   => $vendido >= $meta,
        ];
    }
}
