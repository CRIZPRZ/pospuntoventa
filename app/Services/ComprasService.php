<?php

namespace App\Services;

use App\Models\PedidoProveedor;
use App\Models\Producto;
use App\Models\ProductoNegado;
use App\Support\Cantidad;
use App\Support\Fechas;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué comprar (según lo que se vende) y qué mercancía está parada.
 *
 * Una venta cuenta en el día de la VENTA (no el de captura), menos canceladas y devoluciones. Un kit cuenta
 * como venta de cada una de sus piezas, y lo vendido en Mercado Libre sale del kardex (no crea ventas).
 * Los kits y los productos que no controlan existencias quedan fuera: no se surten.
 */
class ComprasService
{
    /** Con menos días de datos que esto, el ritmo se calcula como si fueran estos: 5 piezas en un día no son 35 por semana. */
    private const MIN_DIAS = 7;

    /** Movimiento con que arrancó el kardex: existencia que ya había, no es mercancía que llegó. */
    private const NOTA_ARRANQUE = 'Existencia al activar el kardex';

    /**
     * @param  int  $diasVenta  cuántos días hacia atrás se miran para saber el ritmo
     * @param  int  $diasCompra  para cuántos días se quiere tener mercancía
     */
    public function sugerencia(int $empresaId, ?int $sucursalId, int $diasVenta, int $diasCompra): array
    {
        $desde = Fechas::haceDias($diasVenta);
        $vendido = $this->vendido($empresaId, $sucursalId, $desde);
        $primeraDelNegocio = $this->ventas($empresaId, $sucursalId)->min('v.created_at');
        $enCamino = $this->enCamino($sucursalId);
        $general = InventarioService::stockMinimoGeneral($empresaId);
        $negados = $this->pendientesNegados($sucursalId)->whereNotNull('producto_id')->get()->keyBy('producto_id');

        $productos = $this->surtibles($sucursalId)
            ->whereIn('id', $vendido->filter(fn ($v) => $v['piezas'] > 0)->keys()->merge($negados->keys()))
            ->with(['proveedor:id,nombre,telefono', 'proveedores:id,nombre', 'categoria:id,nombre'])
            ->get(['id', 'nombre', 'codigo_barras', 'categoria_id', 'proveedor_id', 'precio_compra', 'stock', 'stock_minimo', 'unidad', 'created_at']);
        $agotado = $this->diasAgotado($empresaId, $productos, $desde);

        $lista = $productos->map(function (Producto $p) use ($vendido, $primeraDelNegocio, $desde, $agotado, $enCamino, $general, $diasCompra, $negados) {
            $v = $vendido[$p->id] ?? ['piezas' => 0];
            // Desde cuándo se pudo vender: ni antes de darlo de alta ni antes de empezar a usar el sistema
            // (las ventas capturadas después pueden ser anteriores al alta).
            $ritmo = 0;
            if ($v['piezas'] > 0) {
                $inicio = max($desde, min(max($p->created_at, Carbon::parse($primeraDelNegocio)), Carbon::parse($v['primera'])));
                $dias = max(self::MIN_DIAS, $inicio->diffInDays(now()) - ($agotado[$p->id] ?? 0));
                $ritmo = $v['piezas'] / $dias;
            }
            $stock = max(0, $p->stock);
            $camino = $enCamino[$p->id] ?? 0;
            $necesita = max((int) ceil(round($ritmo * $diasCompra, 4)), $p->stockMinimoEfectivo($general), $negados[$p->id]->piezas ?? 0);

            return [
                'id' => $p->id, 'nombre' => $p->nombre, 'codigo_barras' => $p->codigo_barras, 'categoria' => $p->categoria?->nombre,
                'stock' => $p->stock, 'unidad' => $p->unidad, 'precio_compra' => (float) $p->precio_compra,
                'proveedor_id' => $p->proveedor?->id, 'proveedor' => $p->proveedor?->only(['id', 'nombre', 'telefono']),
                'proveedores' => $p->proveedores,
                'vendidas' => max(0, Cantidad::num($v['piezas'])), 'por_semana' => round($ritmo * 7, 1), 'dura_dias' => $ritmo > 0 ? (int) floor($stock / $ritmo) : ($stock > 0 ? null : 0),
                'negadas' => isset($negados[$p->id]) ? $negados[$p->id]->only(['piezas', 'veces']) : null,
                'en_camino' => $camino, 'pedir' => max(0, (int) ceil($necesita - $stock - $camino)), // a granel también se piden enteros,
            ];
        })->where('pedir', '>', 0)->sortBy([['dura_dias', 'asc'], ['vendidas', 'desc']])->values();

        return [
            'productos'      => $lista,
            // 0 = no hubo ventas en el periodo.
            'dias_con_datos' => $vendido->isNotEmpty() && $primeraDelNegocio ? (int) min($diasVenta, Carbon::parse($primeraDelNegocio)->diffInDays(now())) : 0,
            // Agotados que no se vendieron en el periodo: no hay con qué sugerir cuántos.
            'agotados_sin_ventas' => $this->surtibles($sucursalId)->where('stock', '<=', 0)
                ->pluck('id')->reject(fn ($id) => ($vendido[$id]['piezas'] ?? 0) > 0 || isset($enCamino[$id]) || isset($negados[$id]))->count(),
        ];
    }

    /**
     * Lo que han pedido y no había, lo más pedido primero. `producto` null = no está en Productos.
     * `lista`: `si` = iba en la última lista de compra, `nuevo` = lo pidieron después, `no` = quedó de antes,
     * null = nunca han bajado una lista.
     */
    public function negados(?int $sucursalId): Collection
    {
        $enCamino = $this->enCamino($sucursalId);
        // También cuentan los ya cerrados: si todo lo de la lista llegó, lo que queda se pidió después.
        $ultima = ProductoNegado::query()->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->whereNotNull('lista_at')->latest('lista_at')->first()?->lista_at;

        return $this->pendientesNegados($sucursalId)->with('producto:id,nombre,stock,unidad')->orderByDesc('veces')->orderByDesc('updated_at')->get()
            ->map(fn (ProductoNegado $n) => $n->only(['id', 'piezas', 'veces', 'updated_at']) + [
                'nombre' => $n->producto?->nombre ?? $n->nombre, 'producto' => $n->producto, 'en_camino' => $enCamino[$n->producto_id] ?? 0,
                'lista' => ! $ultima ? null : ($n->lista_at ? 'si' : ($n->updated_at->gte($ultima) ? 'nuevo' : 'no')),
            ]);
    }

    /** Estos negados salieron en la lista de compra que se bajó. */
    public function negadosEnLista(array $negados, ?int $sucursalId): void
    {
        $this->sinCambios($negados, $sucursalId)->toBase()->update(['lista_at' => now()]); // toBase: no toca updated_at, que es cuándo lo pidieron
    }

    /** Volvieron de surtir: quita los que se consiguieron. Los demás siguen pendientes para la próxima vuelta. */
    public function surtirNegados(array $negados, ?int $sucursalId): int
    {
        return DB::transaction(function () use ($negados, $sucursalId) {
            $quitados = $this->sinCambios($negados, $sucursalId)->update(['cerrado_at' => now()]);
            $this->pendientesNegados($sucursalId)->toBase()->update(['lista_at' => null]);

            return $quitados;
        });
    }

    /** Pendientes de [{id, veces}] que nadie volvió a pedir desde que se vieron en pantalla. */
    private function sinCambios(array $negados, ?int $sucursalId)
    {
        return $this->pendientesNegados($sucursalId)->where(function ($q) use ($negados) {
            $q->whereRaw('1 = 0');
            foreach (collect($negados)->groupBy('veces') as $veces => $grupo) {
                $q->orWhere(fn ($g) => $g->where('veces', $veces)->whereIntegerInRaw('id', $grupo->pluck('id')->all()));
            }
        });
    }

    /** Anota un producto negado. Si ya estaba pendiente suma las piezas en vez de repetirlo. */
    public function anotarNegado(?Producto $producto, string $nombre, int $piezas, ?int $sucursalId, int $userId): ProductoNegado
    {
        $nombre = trim($producto?->nombre ?? $nombre);
        $q = $this->pendientesNegados($sucursalId);

        return DB::transaction(function () use ($q, $producto, $nombre, $piezas, $userId) {
            $previo = ($producto ? $q->where('producto_id', $producto->id)
                : $q->whereNull('producto_id')->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)]))->lockForUpdate()->first();
            if (! $previo) {
                return ProductoNegado::create(['producto_id' => $producto?->id, 'nombre' => $nombre, 'piezas' => $piezas, 'user_id' => $userId]);
            }
            $previo->update(['piezas' => $previo->piezas + $piezas, 'veces' => $previo->veces + 1, 'user_id' => $userId, 'lista_at' => null]);

            return $previo;
        });
    }

    private function pendientesNegados(?int $sucursalId)
    {
        return ProductoNegado::pendientes()->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId));
    }

    /** Productos con existencia que no se han vendido en $dias o más. */
    public function estancada(int $empresaId, ?int $sucursalId, int $dias): array
    {
        $limite = now()->subDays($dias);
        $ultimas = $this->vendido($empresaId, $sucursalId, null);
        // Se había acabado y volvió a llegar hace poco: todavía no ha tenido tiempo de venderse.
        $reciente = DB::table('inventario_movimientos')->where('empresa_id', $empresaId)->where('created_at', '>', $limite)
            ->where('stock_antes', '<=', 0)->where('stock_despues', '>', 0)
            ->where(fn ($q) => $q->whereNull('nota')->orWhere('nota', '!=', self::NOTA_ARRANQUE))
            ->distinct()->pluck('producto_id')->flip();

        $conStock = $this->surtibles($sucursalId)->where('stock', '>', 0)->with(['proveedor:id,nombre', 'categoria:id,nombre', 'marca:id,nombre'])
            ->get(['id', 'nombre', 'codigo_barras', 'categoria_id', 'marca_id', 'proveedor_id', 'precio', 'precio_compra', 'stock', 'unidad', 'created_at']);

        $lista = $conStock->filter(fn (Producto $p) => $p->created_at <= $limite && ! isset($reciente[$p->id])
                && (! isset($ultimas[$p->id]) || Carbon::parse($ultimas[$p->id]['ultima']) < $limite))
            ->map(function (Producto $p) use ($ultimas) {
                $ultima = isset($ultimas[$p->id]) ? Carbon::parse($ultimas[$p->id]['ultima']) : null;

                return [
                    'id' => $p->id, 'nombre' => $p->nombre, 'codigo_barras' => $p->codigo_barras,
                    'categoria' => $p->categoria?->nombre, 'marca' => $p->marca?->nombre, 'proveedor' => $p->proveedor?->nombre,
                    'stock' => $p->stock, 'unidad' => $p->unidad, 'precio' => (float) $p->precio, 'precio_compra' => (float) $p->precio_compra,
                    'parado' => round($p->stock * (float) $p->precio_compra, 2),
                    'ultima_venta' => $ultima?->toIso8601String(), 'dias' => (int) ($ultima ?? $p->created_at)->diffInDays(now()),
                ];
            })->sortBy([['parado', 'desc'], ['dias', 'desc']])->values();

        return [
            'productos' => $lista,
            'resumen'   => [
                'productos' => $lista->count(), 'piezas' => Cantidad::num($lista->sum('stock')), 'parado' => round($lista->sum('parado'), 2),
                'inventario' => round($conStock->sum(fn ($p) => $p->stock * (float) $p->precio_compra), 2),
                'sin_costo' => $lista->where('precio_compra', '<=', 0)->count(),
            ],
        ];
    }

    /** Recibe el pedido: entra al inventario lo que llegó y el pedido se cierra. Lo que faltó vuelve a sugerirse. */
    public function recibir(PedidoProveedor $pedido, array $items, bool $actualizarCosto, int $userId): PedidoProveedor
    {
        return DB::transaction(function () use ($pedido, $items, $actualizarCosto, $userId) {
            $pedido = PedidoProveedor::lockForUpdate()->findOrFail($pedido->id);
            abort_if($pedido->estado !== 'pendiente', 422, "El pedido {$pedido->folio} ya está {$pedido->estado}.");

            $entrada = app(InventarioService::class)->registrarEntrada($items, $pedido->proveedor_id, "Pedido {$pedido->folio}", $actualizarCosto, $userId);
            $pedido->update(['estado' => 'recibido', 'entrada_id' => $entrada->id]);

            return $pedido->setRelation('entrada', $entrada);
        });
    }

    /** Piezas pedidas que no han llegado: [producto_id => cantidad]. */
    private function enCamino(?int $sucursalId): array
    {
        $total = [];
        PedidoProveedor::where('estado', 'pendiente')->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))->pluck('items')
            ->each(function (array $items) use (&$total) {
                foreach ($items as $i) {
                    $total[$i['producto_id']] = ($total[$i['producto_id']] ?? 0) + $i['cantidad'];
                }
            });

        return $total;
    }

    /** [producto_id => {piezas (netas), primera, ultima}] desde una fecha; null = todo el historial. */
    private function vendido(int $empresaId, ?int $sucursalId, ?CarbonInterface $desde): Collection
    {
        $total = [];
        $sumar = function (int $id, int|float $piezas, ?string $primera, ?string $ultima) use (&$total) {
            $t = $total[$id] ?? ['piezas' => 0, 'primera' => $primera, 'ultima' => $ultima];
            $total[$id] = ['piezas' => $t['piezas'] + $piezas, 'primera' => min($t['primera'] ?? $primera, $primera ?? $t['primera']), 'ultima' => max($t['ultima'], $ultima)];
        };
        $items = fn () => $this->ventas($empresaId, $sucursalId)->join('venta_items as i', 'i.venta_id', '=', 'v.id')
            ->when($desde, fn ($q) => $q->where('v.created_at', '>=', $desde));
        $fecha = 'CASE WHEN i.cantidad > 0 THEN v.created_at END'; // la fecha de una devolución no es de venta

        foreach ($items()->whereNotNull('i.producto_id')->whereNull('i.componentes')->groupBy('i.producto_id')
            ->selectRaw("i.producto_id, SUM(i.cantidad) piezas, MIN({$fecha}) primera, MAX({$fecha}) ultima")->get() as $f) {
            $sumar($f->producto_id, (float) $f->piezas, $f->primera, $f->ultima);
        }
        foreach ($items()->whereNotNull('i.componentes')->select(['i.componentes', 'i.cantidad', 'v.created_at'])->cursor() as $f) {
            $cuando = $f->cantidad > 0 ? $f->created_at : null;
            foreach (json_decode($f->componentes, true) ?: [] as $c) {
                $sumar((int) $c['producto_id'], (int) $f->cantidad * (int) $c['cantidad'], $cuando, $cuando);
            }
        }
        foreach (DB::table('inventario_movimientos')->where('empresa_id', $empresaId)->where('tipo', 'mercado_libre')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))->when($desde, fn ($q) => $q->where('created_at', '>=', $desde))
            ->groupBy('producto_id')->havingRaw('SUM(cantidad) < 0')
            ->selectRaw('producto_id, SUM(cantidad) piezas, MIN(created_at) primera, MAX(created_at) ultima')->get() as $f) {
            $sumar($f->producto_id, -(float) $f->piezas, $f->primera, $f->ultima);
        }

        // Solo devoluciones en el periodo: no hubo venta.
        return collect($total)->filter(fn ($t) => $t['ultima'] !== null);
    }

    /**
     * Días que cada producto estuvo en cero dentro del periodo. Sin esto, lo que se acabó pronto parecería
     * venderse poco y se pediría de menos.
     */
    private function diasAgotado(int $empresaId, Collection $productos, CarbonInterface $desde): array
    {
        $movs = DB::table('inventario_movimientos')->where('empresa_id', $empresaId)->where('created_at', '>=', $desde)
            ->where(fn ($q) => $q->where('stock_antes', '<=', 0)->orWhere('stock_despues', '<=', 0))
            ->where(fn ($q) => $q->whereNull('nota')->orWhere('nota', '!=', self::NOTA_ARRANQUE))
            ->orderBy('id')->get(['producto_id', 'stock_antes', 'stock_despues', 'created_at'])->groupBy('producto_id');

        return $productos->mapWithKeys(function (Producto $p) use ($movs, $desde) {
            $inicio = max($desde, $p->created_at); // antes del alta no estaba agotado: no existía
            $lista = $movs[$p->id] ?? collect();
            $cero = ($lista->isEmpty() ? $p->stock : $lista->first()->stock_antes) <= 0 ? $inicio : null;
            $dias = 0.0;
            foreach ($lista as $m) {
                $cuando = Carbon::parse($m->created_at);
                if ($m->stock_despues <= 0) {
                    $cero ??= $cuando;
                } elseif ($cero) {
                    $dias += max(0, $cero->diffInDays($cuando));
                    $cero = null;
                }
            }

            return [$p->id => $dias + ($cero ? $cero->diffInDays(now()) : 0)];
        })->all();
    }

    private function ventas(int $empresaId, ?int $sucursalId): Builder
    {
        return DB::table('ventas as v')->where('v.empresa_id', $empresaId)->where('v.estado', '!=', 'cancelada')
            ->when($sucursalId, fn ($q) => $q->where('v.sucursal_id', $sucursalId));
    }

    private function surtibles(?int $sucursalId)
    {
        return Producto::where('activo', true)->where('es_kit', false)->where('control_stock', true)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId));
    }
}
