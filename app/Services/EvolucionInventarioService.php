<?php

namespace App\Services;

use App\Support\Fechas;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cuánto valía el inventario cada día y por qué cambió (compras, productos nuevos, ventas, otros).
 *
 * Hoy se lee de los productos; los días anteriores, de la foto nocturna (`inventario_diario`). Si un día
 * no tiene foto se reconstruye con el kardex: lo de hoy menos lo que se movió después, a precios actuales.
 * Mismo conjunto que "Inventario actual" de Reportes: productos activos.
 *
 * Recibe la empresa explícita: la foto nocturna corre sin tenant.
 */
class EvolucionInventarioService
{
    public const MAX_DIAS = 366;

    /** Nota de la migración del kardex: existencia que ya había, no es mercancía que entró. */
    private const NOTA_ARRANQUE = 'Existencia al activar el kardex';

    /**
     * Subir existencias a mano cuenta como compra (muchos negocios no usan Surtir), salvo con estos
     * motivos. Son los de `motivosAjuste.js` en el frontend, menos el de compra.
     */
    public const MOTIVOS_NO_COMPRA = ['Conteo físico', 'Merma', 'Producto dañado', 'Error de captura', 'Regalo / muestra', 'Robo o faltante'];

    private const CERO = ['unidades' => 0, 'costo' => 0.0, 'venta' => 0.0];

    /** null = el negocio todavía no tiene movimientos en esas fechas. */
    public function evolucion(int $empresaId, ?int $sucursalId, string $desde, string $hasta): ?array
    {
        $hoy = Fechas::hoy();
        $primero = DB::table('inventario_movimientos')->where('empresa_id', $empresaId)->min(DB::raw(Fechas::sqlDia('created_at')));
        if (! $primero) {
            return null;
        }
        $desde = max($desde, $primero);
        $hasta = min($hasta, $hoy);
        if ($desde > $hasta) {
            return null;
        }
        $desde = max($desde, Carbon::parse($hasta)->subDays(self::MAX_DIAS - 1)->toDateString());
        $antes = Carbon::parse($desde)->subDay()->toDateString();

        [$valores, $aproximado] = $this->valores($empresaId, $sucursalId, $antes, $hasta);
        $flujos = $this->flujos($empresaId, $sucursalId, $desde, $hasta);

        $dias = [];
        $suma = ['compras' => self::CERO, 'nuevos' => self::CERO, 'vendido' => self::CERO];
        for ($d = Carbon::parse($desde); $d->toDateString() <= $hasta; $d->addDay()) {
            $fecha = $d->toDateString();
            $delDia = $flujos[$fecha] ?? [];
            $dia = ['fecha' => $fecha] + $this->conGanancia($valores[$fecha]);
            foreach (array_keys($suma) as $clase) {
                $dia[$clase] = $this->conGanancia($delDia[$clase] ?? self::CERO);
                $suma[$clase] = $this->mas($suma[$clase], $delDia[$clase] ?? self::CERO);
            }
            $dias[] = $dia;
        }

        // Lo que falta para cuadrar: mermas, conteos, cambios de precio, productos borrados, Mercado Libre.
        $otros = $this->mas($valores[$hasta], $valores[$antes], -1);
        $otros = $this->mas($this->mas($this->mas($otros, $suma['compras'], -1), $suma['nuevos'], -1), $suma['vendido']);

        return [
            'desde'      => $desde,
            'hasta'      => $hasta,
            'inicio'     => ['fecha' => $antes] + $this->conGanancia($valores[$antes]),
            'compras'    => $this->conGanancia($suma['compras']),
            'nuevos'     => $this->conGanancia($suma['nuevos']),
            'vendido'    => $this->conGanancia($suma['vendido']),
            'otros'      => $this->conGanancia($otros),
            'fin'        => $this->conGanancia($valores[$hasta]),
            'dias'       => $dias,
            'aproximado' => $aproximado,
        ];
    }

    /** Guarda el valor con que cerró un día. No pisa una foto existente: ya tendría precios más nuevos. */
    public function tomarFoto(int $empresaId, string $fecha): void
    {
        foreach ($this->sucursales($empresaId, null) as $sucursal) {
            [$valores] = $this->valores($empresaId, $sucursal, $fecha, $fecha);
            DB::table('inventario_diario')->insertOrIgnore($valores[$fecha] + [
                'empresa_id' => $empresaId, 'sucursal_id' => $sucursal, 'fecha' => $fecha, 'created_at' => now(),
            ]);
        }
    }

    /** [fecha => valor al cierre] sumando sucursales, y si algún día se tuvo que reconstruir. */
    private function valores(int $empresaId, ?int $sucursalId, string $desde, string $hasta): array
    {
        $hoy = Fechas::hoy();
        $sumas = 'SUM(p.stock) unidades, SUM(p.stock * COALESCE(p.precio_compra, 0)) costo, SUM(p.stock * p.precio) venta';
        $suc = 'COALESCE(p.sucursal_id, 0)';
        $dia = Fechas::sqlDia('m.created_at');
        $borrado = Fechas::sqlDia('p.deleted_at');

        $actual = $this->productos($empresaId, $sucursalId)->whereNull('p.deleted_at')
            ->selectRaw("{$suc} suc, {$sumas}")->groupByRaw($suc)->get()->keyBy('suc');
        // Productos borrados después: ese día todavía contaban.
        $borrados = $this->productos($empresaId, $sucursalId)->where('p.deleted_at', '>', Fechas::finDia($desde))
            ->selectRaw("{$suc} suc, {$borrado} dia, {$sumas}")->groupByRaw("{$suc}, {$borrado}")->get()->groupBy('suc');
        $movs = $this->movimientos($empresaId, $sucursalId)->where('m.created_at', '>', Fechas::finDia($desde))
            ->selectRaw("{$suc} suc, {$dia} dia, SUM(m.cantidad) unidades, SUM(m.cantidad * COALESCE(p.precio_compra, 0)) costo, SUM(m.cantidad * p.precio) venta")
            ->groupByRaw("{$suc}, {$dia}")->get()->groupBy('suc');
        $fotos = DB::table('inventario_diario')->where('empresa_id', $empresaId)
            ->when($sucursalId !== null, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->whereBetween('fecha', [$desde, $hasta])->get()
            ->keyBy(fn ($f) => $f->sucursal_id . '|' . substr((string) $f->fecha, 0, 10));

        $total = [];
        $aproximado = false;
        for ($d = Carbon::parse($desde); $d->toDateString() <= $hasta; $d->addDay()) {
            $total[$d->toDateString()] = self::CERO;
        }
        foreach ($this->sucursales($empresaId, $sucursalId) as $s) {
            $valor = $this->mas(self::CERO, (array) ($actual[$s] ?? self::CERO));
            // De hoy hacia atrás, deshaciendo lo que pasó en cada día.
            $cambios = [];
            foreach ($movs[$s] ?? [] as $m) {
                $cambios[$m->dia] = $this->mas($cambios[$m->dia] ?? self::CERO, (array) $m, -1);
            }
            foreach ($borrados[$s] ?? [] as $b) {
                $cambios[$b->dia] = $this->mas($cambios[$b->dia] ?? self::CERO, (array) $b);
            }
            for ($d = Carbon::parse($hoy); $d->toDateString() >= $desde; $d->subDay()) {
                $fecha = $d->toDateString();
                if (isset($total[$fecha])) {
                    $foto = $fecha === $hoy ? null : ($fotos["{$s}|{$fecha}"] ?? null);
                    $aproximado = $aproximado || (! $foto && $fecha !== $hoy);
                    $total[$fecha] = $this->mas($total[$fecha], $foto ? (array) $foto : $valor);
                }
                $valor = $this->mas($valor, $cambios[$fecha] ?? self::CERO);
            }
        }

        return [$total, $aproximado];
    }

    /** [fecha => [compras|nuevos|vendido => valor]]. Vendido va en positivo. */
    private function flujos(int $empresaId, ?int $sucursalId, string $desde, string $hasta): array
    {
        $dia = Fechas::sqlDia('m.created_at');
        $motivos = implode(',', array_fill(0, count(self::MOTIVOS_NO_COMPRA), '?'));
        $clase = "CASE WHEN m.tipo = 'entrada' OR (m.tipo = 'ajuste' AND m.cantidad > 0 AND (m.nota IS NULL OR m.nota NOT IN ({$motivos}))) THEN 'compras'
            WHEN m.tipo IN ('inicial', 'importacion') THEN 'nuevos'
            WHEN m.tipo IN ('venta', 'cancelacion', 'devolucion') THEN 'vendido' END";

        $filas = DB::query()->fromSub(
            $this->movimientos($empresaId, $sucursalId)
                ->whereBetween('m.created_at', [Fechas::inicioDia($desde), Fechas::finDia($hasta)])
                ->selectRaw("{$dia} dia, {$clase} clase, m.cantidad, m.cantidad * COALESCE(m.costo_unitario, p.precio_compra, 0) costo, m.cantidad * p.precio venta", self::MOTIVOS_NO_COMPRA),
            'x'
        )->whereNotNull('clase')->selectRaw('dia, clase, SUM(cantidad) unidades, SUM(costo) costo, SUM(venta) venta')->groupBy('dia', 'clase')->get();

        $flujos = [];
        foreach ($filas as $f) {
            $flujos[$f->dia][$f->clase] = $this->mas(self::CERO, (array) $f, $f->clase === 'vendido' ? -1 : 1);
        }

        return $flujos;
    }

    /** @return int[] sucursales con productos (0 = sin sucursal). */
    private function sucursales(int $empresaId, ?int $sucursalId): array
    {
        return $sucursalId !== null ? [$sucursalId]
            : DB::table('productos')->where('empresa_id', $empresaId)->distinct()->pluck('sucursal_id')->map(fn ($s) => (int) $s)->unique()->values()->all();
    }

    private function productos(int $empresaId, ?int $sucursalId): Builder
    {
        return $this->filtrar(DB::table('productos as p'), $empresaId, $sucursalId);
    }

    private function movimientos(int $empresaId, ?int $sucursalId): Builder
    {
        return $this->filtrar(DB::table('inventario_movimientos as m')->join('productos as p', 'p.id', '=', 'm.producto_id'), $empresaId, $sucursalId)
            ->where('m.empresa_id', $empresaId)
            ->where(fn ($q) => $q->whereNull('m.nota')->orWhere('m.nota', '!=', self::NOTA_ARRANQUE));
    }

    private function filtrar(Builder $q, int $empresaId, ?int $sucursalId): Builder
    {
        return $q->where('p.empresa_id', $empresaId)->where('p.activo', true)
            ->when($sucursalId !== null, fn ($w) => $sucursalId === 0 ? $w->whereNull('p.sucursal_id') : $w->where('p.sucursal_id', $sucursalId));
    }

    private function mas(array $a, array $b, int $signo = 1): array
    {
        return [
            'unidades' => \App\Support\Cantidad::num((float) $a['unidades'] + $signo * (float) $b['unidades']),
            'costo'    => round((float) $a['costo'] + $signo * (float) $b['costo'], 2),
            'venta'    => round((float) $a['venta'] + $signo * (float) $b['venta'], 2),
        ];
    }

    private function conGanancia(array $v): array
    {
        return $v + ['ganancia' => round($v['venta'] - $v['costo'], 2)];
    }
}
