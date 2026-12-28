<?php

namespace App\Services;

use App\Models\Abono;
use App\Models\Caja;
use App\Models\FondoCaja;
use App\Models\MovimientoCaja;
use App\Models\PagoProveedor;
use App\Models\PedidoPago;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dinero de la caja principal (turno abierto) y de los fondos (las cajas que crea el negocio).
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

    /** Turnos abiertos de la sucursal. */
    public function cajasAbiertas(?int $sucursalId): Builder
    {
        return Caja::where('estado', 'abierta')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderBy('id');
    }

    /** Caja que se elige sola para un pago o un abono: la de quien registra; si no tiene, la única abierta. */
    public function cajaSugerida(User $user, ?int $sucursalId): ?Caja
    {
        if ($propia = $this->cajaAbierta($user, $sucursalId)) {
            return $propia;
        }
        $abiertas = $this->cajasAbiertas($sucursalId)->limit(2)->get();

        return $abiertas->count() === 1 ? $abiertas[0] : null;
    }

    /** Cajas abiertas para elegir en pantalla. */
    public function opciones(User $user, ?int $sucursalId): Collection
    {
        $sugerida = $this->cajaSugerida($user, $sucursalId)?->id;

        return $this->cajasAbiertas($sucursalId)->with('user:id,name')->get()
            ->map(fn (Caja $c) => ['id' => $c->id, 'nombre' => $c->user?->name, 'sugerida' => $c->id === $sugerida]);
    }

    /**
     * Turno al que entra (o del que sale) un pago en efectivo de un cliente, ya bloqueado para que no se cierre
     * mientras tanto. `caja_id` en `$datos`: id = esa caja; null = no pasó por la caja. Si no viene (apps
     * anteriores) se usa la sugerida.
     */
    public function cajaDeEfectivo(array $datos, User $user, ?int $sucursalId): ?Caja
    {
        if ($datos['metodo_pago'] !== 'efectivo') {
            return null;
        }
        $elegida = array_key_exists('caja_id', $datos);
        $id = $elegida ? $datos['caja_id'] : $this->cajaSugerida($user, $sucursalId)?->id;

        $caja = $id ? Caja::whereKey($id)->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))->lockForUpdate()->first() : null;
        if ($caja?->estado !== 'abierta') {
            abort_if($id && $elegida, 422, 'Esa caja ya se cerró. Elige otra opción.');

            return null;
        }

        return $caja;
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

    /** Efectivo que debe haber en la caja de ventas, con lo que entró y salió por movimientos, abonos, anticipos de pedidos y pagos a proveedores. */
    public function resumenCaja(Caja $caja): array
    {
        $sumar = fn (string $columna) => round((float) MovimientoCaja::whereNull('cancelado_at')->where($columna, $caja->id)->sum('monto'), 2);
        $entradas = $sumar('destino_caja_id');
        $salidas  = $sumar('origen_caja_id');
        $abonos   = round((float) Abono::where('caja_id', $caja->id)->sum('monto'), 2);
        $anticipos = round((float) PedidoPago::where('caja_id', $caja->id)->sum('monto'), 2);
        $pagos    = round((float) PagoProveedor::where('caja_id', $caja->id)->sum('monto'), 2);

        return [
            'entradas_movimientos' => $entradas,
            'salidas_movimientos'  => $salidas,
            'abonos_clientes'      => $abonos,
            'anticipos_pedidos'    => $anticipos,
            'pagos_proveedores'    => $pagos,
            'efectivo_esperado'    => round((float) $caja->fondo_inicial + (float) $caja->total_efectivo + $entradas + $abonos + $anticipos - $salidas - $pagos, 2),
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

    /**
     * Conteo físico de una caja: queda como movimiento `conteo` y la diferencia ajusta el saldo
     * (sobra = entra, falta = sale). Si cuadra se guarda con monto 0, para saber quién y cuándo contó.
     */
    public function contar(FondoCaja $fondo, float $contado, ?string $nota, User $user): array
    {
        return DB::transaction(function () use ($fondo, $contado, $nota, $user) {
            FondoCaja::whereKey($fondo->id)->lockForUpdate()->first();
            $esperado   = $this->saldos([$fondo->id])[$fondo->id];
            $diferencia = round($contado - $esperado, 2);
            $resultado  = match (true) {
                $diferencia > 0 => 'Sobraron',
                $diferencia < 0 => 'Faltaron',
                default         => 'Cuadró',
            };
            $motivo = $resultado . ($diferencia != 0 ? ' $' . number_format(abs($diferencia), 2) : '')
                . ': se contaron $' . number_format($contado, 2) . ' y debía haber $' . number_format($esperado, 2)
                . ($nota ? ". $nota" : '');

            MovimientoCaja::create([
                'sucursal_id' => $fondo->sucursal_id, 'tipo' => 'conteo', 'monto' => abs($diferencia),
                ($diferencia < 0 ? 'origen_fondo_id' : 'destino_fondo_id') => $fondo->id,
                'motivo' => $motivo, 'user_id' => $user->id,
            ]);

            return ['contado' => $contado, 'esperado' => $esperado, 'diferencia' => $diferencia];
        });
    }

    /**
     * Al cerrar: pasa a otra caja parte del efectivo contado. No exige saldo porque el límite es lo
     * contado (puede sobrar dinero); la diferencia la calcula el cierre. Llamar en una transacción.
     */
    public function guardarAlCerrar(Caja $caja, FondoCaja $destino, float $monto, User $user): void
    {
        $datos = ['origen_caja_id' => $caja->id, 'destino_fondo_id' => $destino->id];
        $this->bloquear($datos);
        MovimientoCaja::create($datos + [
            'sucursal_id' => $caja->sucursal_id, 'tipo' => 'traspaso', 'monto' => $monto,
            'motivo' => 'Al cerrar la caja', 'user_id' => $user->id,
        ]);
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
        return [Sucursal::find($caja->sucursal_id)?->nombre_caja_ventas ?: 'Caja principal', $this->resumenCaja($caja)['efectivo_esperado']];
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
