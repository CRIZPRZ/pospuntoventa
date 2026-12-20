<?php

namespace App\Services;

use App\Models\Caja;
use App\Models\FondoCaja;
use App\Models\MovimientoCaja;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Dinero de la caja de ventas (turno abierto) y de los fondos (caja chica, grande…).
 *
 * Los saldos se calculan de los movimientos no cancelados. Todo lo que saca dinero
 * bloquea primero la caja/fondo (siempre en el mismo orden) y lee el saldo después:
 * así dos personas no sacan el mismo dinero.
 */
class CajaDineroService
{
    /** Turno abierto que usa este usuario, según el modo de caja de la sucursal. */
    public function cajaAbierta(User $user, ?int $sucursalId): ?Caja
    {
        $compartida = $sucursalId && Sucursal::find($sucursalId)?->modo_caja === 'compartida';

        return Caja::where('estado', 'abierta')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->when(! $compartida, fn ($q) => $q->where('user_id', $user->id))
            ->latest('abierta_at')
            ->first();
    }

    /** @return array<int, float> saldo por id de fondo */
    public function saldos(array $fondoIds): array
    {
        $sumar = fn (string $columna) => MovimientoCaja::whereNull('cancelado_at')->whereIn($columna, $fondoIds)
            ->groupBy($columna)->selectRaw("$columna as id, SUM(monto) as total")->pluck('total', 'id');
        $entradas = $sumar('destino_fondo_id');
        $salidas  = $sumar('origen_fondo_id');

        return collect($fondoIds)
            ->mapWithKeys(fn ($id) => [$id => round((float) ($entradas[$id] ?? 0) - (float) ($salidas[$id] ?? 0), 2)])
            ->all();
    }

    /** Efectivo que debe haber en la caja de ventas, con lo que entró y salió por movimientos. */
    public function resumenCaja(Caja $caja): array
    {
        $sumar = fn (string $columna) => round((float) MovimientoCaja::whereNull('cancelado_at')->where($columna, $caja->id)->sum('monto'), 2);
        $entradas = $sumar('destino_caja_id');
        $salidas  = $sumar('origen_caja_id');

        return [
            'entradas_movimientos' => $entradas,
            'salidas_movimientos'  => $salidas,
            'efectivo_esperado'    => round((float) $caja->fondo_inicial + (float) $caja->total_efectivo + $entradas - $salidas, 2),
        ];
    }

    /** @param array $datos tipo, monto, motivo, sucursal_id y los ids de origen/destino */
    public function registrar(array $datos, User $user): MovimientoCaja
    {
        return DB::transaction(function () use ($datos, $user) {
            $this->bloquear($datos);
            $this->exigirSaldo($datos['origen_fondo_id'] ?? null, $datos['origen_caja_id'] ?? null, (float) $datos['monto']);

            return MovimientoCaja::create($datos + ['user_id' => $user->id]);
        });
    }

    public function cancelar(MovimientoCaja $movimiento, User $user): MovimientoCaja
    {
        return DB::transaction(function () use ($movimiento, $user) {
            $this->bloquear($movimiento->getAttributes());
            $mov = MovimientoCaja::lockForUpdate()->findOrFail($movimiento->id);
            abort_if($mov->cancelado_at !== null, 422, 'Este movimiento ya está cancelado.');
            // Cancelar quita el dinero de donde llegó.
            $this->exigirSaldo($mov->destino_fondo_id, $mov->destino_caja_id, (float) $mov->monto);
            $mov->update(['cancelado_at' => now(), 'cancelado_por' => $user->id]);

            return $mov;
        });
    }

    private function nombreYSaldoVentas(Caja $caja): array
    {
        return [Sucursal::find($caja->sucursal_id)?->nombre_caja_ventas ?: 'la caja de ventas', $this->resumenCaja($caja)['efectivo_esperado']];
    }

    private function bloquear(array $mov): void
    {
        $fondos = array_filter([$mov['origen_fondo_id'] ?? null, $mov['destino_fondo_id'] ?? null]);
        $cajas  = array_filter([$mov['origen_caja_id'] ?? null, $mov['destino_caja_id'] ?? null]);

        if ($fondos) {
            FondoCaja::whereIn('id', $fondos)->orderBy('id')->lockForUpdate()->get();
        }
        if ($cajas) {
            $abiertas = Caja::whereIn('id', $cajas)->orderBy('id')->lockForUpdate()->get()->where('estado', 'abierta')->count();
            abort_if($abiertas !== count(array_unique($cajas)), 422, 'Esa caja de ventas ya se cerró; sus movimientos ya no se pueden cambiar.');
        }
    }

    private function exigirSaldo(?int $fondoId, ?int $cajaId, float $monto): void
    {
        if (! $fondoId && ! $cajaId) {
            return;
        }
        [$nombre, $saldo] = $fondoId
            ? [FondoCaja::find($fondoId)->nombre, $this->saldos([$fondoId])[$fondoId]]
            : $this->nombreYSaldoVentas(Caja::find($cajaId));

        abort_if(round($monto - $saldo, 2) > 0, 422, "No alcanza: en {$nombre} hay $" . number_format($saldo, 2) . '.');
    }
}
