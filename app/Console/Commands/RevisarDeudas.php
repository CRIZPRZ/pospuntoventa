<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Antes del 2026-12-26 cancelar una venta a crédito no bajaba la deuda. Solo lista, no cambia nada. */
class RevisarDeudas extends Command
{
    protected $signature = 'clientes:revisar-deudas';

    protected $description = 'Lista clientes cuya deuda no cuadra por ventas a crédito canceladas (solo lectura)';

    public function handle(): int
    {
        $credito = fn () => DB::table('pagos')->join('ventas', 'ventas.id', '=', 'pagos.venta_id')->where('pagos.metodo', 'credito');

        $canceladas = $credito()->where('ventas.estado', 'cancelada')->whereNotNull('ventas.cliente_id')
            ->get(['ventas.cliente_id', 'ventas.folio', 'pagos.monto'])->groupBy('cliente_id');

        $filas = [];
        foreach ($canceladas as $id => $ventas) {
            $cliente = DB::table('clientes')->leftJoin('empresas', 'empresas.id', '=', 'clientes.empresa_id')
                ->where('clientes.id', $id)->first(['clientes.nombre', 'clientes.saldo_credito', 'empresas.nombre as empresa']);
            // Las devoluciones ya vienen en negativo.
            $debe = round((float) $credito()->where('ventas.cliente_id', $id)->where('ventas.estado', '!=', 'cancelada')->sum('pagos.monto')
                - (float) DB::table('abonos')->where('cliente_id', $id)->sum('monto'), 2);
            $marca = round((float) $cliente?->saldo_credito, 2);
            if ($cliente && abs($marca - $debe) >= 0.01) {
                $filas[] = [$cliente->empresa, $id, $cliente->nombre, $marca, $debe, round($marca - $debe, 2), $ventas->pluck('folio')->implode(', ')];
            }
        }

        if (! $filas) {
            $this->info('Todas las deudas cuadran.');

            return self::SUCCESS;
        }
        $this->table(['Negocio', 'Id', 'Cliente', 'Dice que debe', 'Debería', 'De más', 'Ventas canceladas'], $filas);

        return self::SUCCESS;
    }
}
