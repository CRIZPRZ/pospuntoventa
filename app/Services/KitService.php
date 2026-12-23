<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\VentaItem;
use Illuminate\Support\Collection;

/**
 * Kits: un producto (`es_kit`) que se arma con piezas de otros. NO tiene existencias propias: su `stock` en la BD
 * siempre es 0 (así no se cuenta doble en el inventario) y cuántos se pueden armar se calcula de sus piezas.
 */
class KitService
{
    /** Tope cuando ninguna pieza controla existencias. */
    private const SIN_LIMITE = 9999;

    /**
     * Pone en cada kit, SOLO para responder (no guardar el modelo después): `stock` = cuántos se pueden armar,
     * `precio_compra` = lo que cuestan sus piezas, y `componentes`.
     */
    public static function enriquecer(Producto|Collection $productos): void
    {
        $kits = ($productos instanceof Producto ? collect([$productos]) : $productos)->where('es_kit', true);
        if ($kits->isEmpty()) {
            return;
        }
        $kits->each(fn (Producto $k) => $k->loadMissing('piezasKit'));

        foreach ($kits as $kit) {
            $piezas = $kit->piezasKit;
            $kit->unsetRelation('piezasKit');
            $kit->setAttribute('stock', self::alcanza($piezas));
            $kit->setAttribute('precio_compra', self::costoDe($piezas));
            $kit->setAttribute('componentes', $piezas->map(fn (Producto $p) => [
                'producto_id' => $p->id, 'nombre' => $p->nombre, 'cantidad' => (int) $p->pivot->cantidad,
                'stock' => (int) $p->stock, 'control_stock' => (bool) $p->control_stock,
                'precio' => (float) $p->precio, 'costo' => (float) $p->precio_compra, 'eliminado' => $p->trashed(),
            ])->values()->all());
        }
    }

    public static function costo(Producto $producto): float
    {
        return $producto->es_kit ? self::costoDe($producto->piezasKit()->get()) : (float) ($producto->precio_compra ?? 0);
    }

    /** Las piezas de una partida ya vendida que mueven existencias: [[Producto, cantidad por unidad, costo]]. */
    public static function piezasDe(VentaItem $item): array
    {
        if (! $item->componentes) {
            return $item->producto?->control_stock ? [[$item->producto, 1, $item->costo_unitario]] : [];
        }
        $productos = Producto::whereIn('id', array_column($item->componentes, 'producto_id'))->get()->keyBy('id');

        return collect($item->componentes)->filter(fn ($c) => $productos->get($c['producto_id'])?->control_stock)
            ->map(fn ($c) => [$productos[$c['producto_id']], (int) $c['cantidad'], $c['costo']])->values()->all();
    }

    private static function alcanza(Collection $piezas): int
    {
        if ($piezas->isEmpty() || $piezas->contains(fn (Producto $p) => $p->trashed())) {
            return 0;
        }

        return max(0, (int) ($piezas->where('control_stock', true)->map(fn (Producto $p) => intdiv((int) $p->stock, max(1, (int) $p->pivot->cantidad)))->min() ?? self::SIN_LIMITE));
    }

    private static function costoDe(Collection $piezas): float
    {
        return round($piezas->sum(fn (Producto $p) => (float) $p->precio_compra * (int) $p->pivot->cantidad), 2);
    }
}
