<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Venta;
use App\Support\Cantidad;
use Illuminate\Support\Collection;

/** Partidas de una venta: las usa el POS y la entrega de un pedido. Llamar siempre dentro de una transacción. */
class PartidasVentaService
{
    /**
     * Valida y calcula cada partida, con los productos bloqueados y las existencias revisadas.
     * Sin `producto_id` es una venta libre (nombre + precio) y no mueve inventario.
     *
     * @param array $partidas producto_id?, nombre?, cantidad, precio_unitario?, descuento?, costo_unitario?, promocion_id?
     */
    public function preparar(array $partidas, bool $descontarStock = true, bool $libreConFraccion = false): Collection
    {
        ksort($partidas); // validate() pone primero las que traen producto
        $promociones = Promocion::whereIn('id', array_filter(array_column($partidas, 'promocion_id')))->pluck('nombre', 'id');
        $items = collect($partidas)->map(function ($item) use ($promociones, $libreConFraccion) {
            if (empty($item['producto_id'])) {
                $cantidad = Cantidad::num($item['cantidad'], 5);
                abort_if(is_float($cantidad) && ! $libreConFraccion, 422, 'En una venta libre la cantidad debe ser un número entero.');
                $nombre = trim((string) ($item['nombre'] ?? ''));
                if ($nombre === '' || !isset($item['precio_unitario'])) {
                    abort(422, 'La venta libre necesita nombre y precio.');
                }
                $precio = (float) $item['precio_unitario'];
                $descuento = (float) ($item['descuento'] ?? 0);

                return ['producto' => null, 'nombre' => $nombre, 'costo' => (float) ($item['costo_unitario'] ?? 0),
                    'cantidad' => $cantidad, 'precio' => $precio, 'descuento' => $descuento,
                    'subtotal' => max(0, round($precio * $cantidad - $descuento, 2))];
            }

            $producto = Producto::lockForUpdate()->findOrFail($item['producto_id']);
            $cantidad = Cantidad::exigir($producto, $item['cantidad'], 5);

            // Lo que sale del inventario: el producto, o las piezas si es un kit.
            $componentes = null;
            $costo = (float) ($producto->precio_compra ?? 0);
            $piezas = [[$producto, $cantidad, $costo]];
            if ($producto->es_kit) {
                $partes = $producto->piezasKit()->lockForUpdate()->get();
                abort_if($partes->isEmpty() || $partes->contains(fn ($p) => $p->trashed()), 422, "Al kit {$producto->nombre} le falta un producto. Edítalo antes de venderlo.");
                $piezas = $partes->map(fn ($p) => [$p, $p->pivot->cantidad * $cantidad, (float) $p->precio_compra])->all();
                $componentes = $partes->map(fn ($p) => ['producto_id' => $p->id, 'nombre' => $p->nombre, 'cantidad' => (int) $p->pivot->cantidad, 'costo' => (float) $p->precio_compra])->values()->all();
                $costo = round(array_sum(array_map(fn ($c) => $c['cantidad'] * $c['costo'], $componentes)), 2);
            }
            $piezas = array_filter($piezas, fn ($x) => $x[0]->control_stock);

            $precio = (float) ($item['precio_unitario'] ?? $producto->precio);
            $descuento = (float) ($item['descuento'] ?? 0);
            $subtotal = max(0, round($precio * $cantidad - $descuento, 2));

            return ['producto' => $producto, 'nombre' => $producto->nombre, 'costo' => $costo, 'piezas' => $piezas, 'componentes' => $componentes,
                'promocion_id' => isset($promociones[$item['promocion_id'] ?? 0]) ? $item['promocion_id'] : null,
                'promocion' => $promociones[$item['promocion_id'] ?? 0] ?? null]
                + compact('cantidad', 'precio', 'descuento', 'subtotal');
        });

        // Se suma lo que pide toda la venta: el mismo producto puede ir suelto y dentro de un kit.
        if ($descontarStock) {
            foreach ($items->flatMap(fn ($i) => $i['piezas'] ?? [])->groupBy(fn ($x) => $x[0]->id) as $grupo) {
                $p = $grupo[0][0];
                abort_if($p->stock < Cantidad::num($grupo->sum(1)), 422, "Stock insuficiente para {$p->nombre}");
            }
        }

        return $items;
    }

    /** Guarda las partidas y saca las piezas del inventario. */
    public function guardar(Venta $venta, Collection $items, bool $descontarStock = true, ?string $nota = null): void
    {
        foreach ($items as $item) {
            $venta->items()->create([
                'producto_id' => $item['producto']?->id,
                'nombre_producto' => $item['nombre'],
                'precio_unitario' => $item['precio'],
                'costo_unitario' => $item['costo'],
                'cantidad' => $item['cantidad'],
                'unidad' => Cantidad::esGranel($item['producto']?->unidad) ? $item['producto']->unidad : null,
                'descuento' => $item['descuento'],
                'subtotal' => $item['subtotal'],
                'promocion_id' => $item['promocion_id'] ?? null,
                'promocion' => $item['promocion'] ?? null,
                'componentes' => $item['componentes'] ?? null,
            ]);

            $notaItem = implode(' · ', array_filter([empty($item['componentes']) ? null : "En el kit {$item['nombre']}", $nota])) ?: null;
            foreach ($descontarStock ? ($item['piezas'] ?? []) : [] as [$pieza, $salen, $costoPieza]) {
                InventarioService::con(
                    ['tipo' => 'venta', 'referencia' => $venta->folio, 'venta_id' => $venta->id, 'costo_unitario' => $costoPieza, 'nota' => $notaItem],
                    fn () => $pieza->decrement('stock', Cantidad::num($salen))
                );
            }
        }
    }
}
