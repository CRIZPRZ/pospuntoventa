<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Support\Cantidad;
use App\Support\ProrrateoDescuento;

/**
 * Entregar un pedido lo convierte en venta: cuenta en ventas, reportes y meta ese día y baja existencias.
 *
 * El dinero ya entró a la caja cuando el cliente lo dejó (`pedido_pagos`). Por eso la venta no lleva caja y su
 * pago es del método `anticipo`: en los cortes va en su propio renglón y no se suma otra vez al efectivo.
 */
class PedidoEntregaService
{
    public function __construct(private PartidasVentaService $partidas, private LoyaltyService $loyalty) {}

    /** Llamar en una transacción, con el pedido bloqueado. */
    public function entregar(Pedido $pedido, User $user): Venta
    {
        abort_if($pedido->status === 'entregado' || $pedido->venta_id, 422, 'Este pedido ya está entregado.');
        abort_if($pedido->status === 'cancelado', 422, 'El pedido está cancelado.');
        $resta = round((float) $pedido->total - $pedido->montoPagado(), 2);
        abort_if($resta > 0, 422, 'Faltan $' . number_format($resta, 2) . ' por cobrar antes de entregarlo.');

        $total = round((float) $pedido->total, 2);
        $lineas = $pedido->items()->orderBy('id')->get();
        abort_if($lineas->isEmpty(), 422, 'El pedido no tiene productos.');

        // Lo borrado del catálogo se vende como renglón libre: ya no hay existencias que mover.
        $catalogo = Producto::whereIn('id', $lineas->pluck('producto_id')->filter())->get()->keyBy('id');
        $items = $this->partidas->preparar($lineas->map(fn ($l) => [
            'producto_id'     => $catalogo->has($l->producto_id) ? $l->producto_id : null,
            'nombre'          => $l->descripcion,
            'cantidad'        => $l->cantidad,
            'precio_unitario' => $l->precio_unitario,
        ])->all(), libreConFraccion: true);

        // Las partidas suman el importe del pedido sin IVA, con el descuento general ya repartido.
        $base = (float) $pedido->impuesto_pct > 0
            ? min($total, round((float) $lineas->sum('subtotal') * (1 - (float) $pedido->descuento / 100), 2))
            : $total;
        $importes = ProrrateoDescuento::repartir($lineas->map(fn ($l) => (float) $l->subtotal)->values()->all(), $base);
        $items = $items->values()->map(function ($item, $i) use ($importes, $lineas) {
            $producto = $item['producto'];
            $texto = trim($lineas[$i]->descripcion);
            // "Jamón (kg)" ya lleva su unidad aparte.
            $nombre = $producto && $texto === "{$producto->nombre} ({$producto->unidad})" ? $producto->nombre : $texto;

            return ['nombre' => mb_substr($nombre, 0, 255), 'subtotal' => $importes[$i],
                'descuento' => max(0, round($item['precio'] * $item['cantidad'] - $importes[$i], 2))] + $item;
        });

        $venta = Venta::create([
            'empresa_id'       => $pedido->empresa_id,
            'user_id'          => $user->id,
            'sucursal_id'      => $pedido->sucursal_id,
            'cliente_id'       => $pedido->cliente_id,
            'subtotal'         => round($items->sum('subtotal'), 2),
            'descuento'        => round($items->sum('descuento'), 2),
            'impuesto'         => round($total - $base, 2),
            'total'            => $total,
            'tipo_pago'        => 'anticipo',
            'estado'           => 'completada',
            'notas'            => "Pedido {$pedido->folio}",
            'stock_descontado' => true,
        ]);
        $this->partidas->guardar($venta, $items, nota: "Pedido {$pedido->folio}");
        $venta->pagos()->create(['metodo' => 'anticipo', 'monto' => $total, 'cambio' => 0]);

        if ($cliente = $pedido->cliente_id ? Cliente::lockForUpdate()->find($pedido->cliente_id) : null) {
            $config = $this->loyalty->config((int) $pedido->empresa_id);
            $puntos = $this->loyalty->calcularPuntosGanados($config, $total, $items);
            $this->loyalty->registrarGanados($config, $cliente, $venta, $puntos, $venta->sucursal_id, $user->id);
            $venta->update(['puntos_ganados' => max(0, $puntos)]);
        }

        $pedido->update(['status' => 'entregado', 'venta_id' => $venta->id]);

        return $venta;
    }

    /** Se canceló la venta: el pedido vuelve a estar listo y conserva el dinero que dejó el cliente. */
    public function alCancelarVenta(Venta $venta): void
    {
        Pedido::where('venta_id', $venta->id)->update(['venta_id' => null, 'status' => 'listo']);
    }
}
