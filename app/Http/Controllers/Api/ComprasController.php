<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Models\PedidoProveedor;
use App\Models\Producto;
use App\Models\ProductoNegado;
use App\Models\Proveedor;
use App\Services\ComprasService;
use App\Services\MercadoLibreService;
use App\Support\Cantidad;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Qué comprar, pedidos a proveedores y mercancía estancada (Inventario). */
class ComprasController extends Controller
{
    use ScopesBySucursal;

    public function __construct(private ComprasService $compras)
    {
    }

    /** GET /api/inventario/compras?dias_venta=30&dias_compra=7 */
    public function sugerencia(Request $request)
    {
        $this->puedeSurtir($request);
        $data = $request->validate([
            'dias_venta'  => ['nullable', 'integer', Rule::in([14, 30, 60, 90])],
            'dias_compra' => ['nullable', 'integer', 'min:1', 'max:90'],
        ]);

        return response()->json($this->compras->sugerencia((int) app('tenant_id'), $this->sucursalId(), $data['dias_venta'] ?? 30, $data['dias_compra'] ?? 7));
    }

    /** GET /api/inventario/estancada?dias=30 */
    public function estancada(Request $request)
    {
        abort_unless($request->user()->canAny(['ver inventario', 'gestionar productos']), 403, 'No tienes permiso para ver el inventario.');
        $data = $request->validate(['dias' => ['nullable', 'integer', Rule::in([30, 60, 90, 180])]]);

        return response()->json($this->compras->estancada((int) app('tenant_id'), $this->sucursalId(), $data['dias'] ?? 30));
    }

    /** GET /api/inventario/pedidos-proveedor — los que no han llegado y los últimos cerrados. */
    public function pedidos(Request $request)
    {
        $this->puedeSurtir($request);
        $q = fn () => $this->applySucursalScope(PedidoProveedor::with(['proveedor:id,nombre,telefono', 'user:id,name', 'entrada:id,folio']))->orderByDesc('id');

        return response()->json([
            'pendientes' => $q()->where('estado', 'pendiente')->get(),
            'cerrados'   => $q()->where('estado', '!=', 'pendiente')->limit(20)->get(),
        ]);
    }

    /** POST /api/inventario/pedidos-proveedor {proveedor_id?, items: [{producto_id, cantidad, costo_unitario?}]} */
    public function guardarPedido(Request $request)
    {
        $this->puedeSurtir($request);
        $data = $request->validate(['proveedor_id' => ['nullable', 'integer']] + $this->reglasItems(1),
            ['items.required' => 'Agrega al menos un producto.']);
        abort_if(! empty($data['proveedor_id']) && ! Proveedor::whereKey($data['proveedor_id'])->exists(), 422, 'El proveedor no existe.');

        $productos = $this->applySucursalScope(Producto::where('es_kit', false))->whereIn('id', array_column($data['items'], 'producto_id'))->get()->keyBy('id');
        abort_if($productos->count() !== count($data['items']), 422, 'Uno de los productos ya no existe. Actualiza la lista.');

        $pedido = PedidoProveedor::create([
            'proveedor_id' => $data['proveedor_id'] ?? null, 'user_id' => $request->user()->id, 'estado' => 'pendiente',
            'items' => array_map(fn ($i) => [
                'producto_id' => (int) $i['producto_id'], 'nombre' => $productos[$i['producto_id']]->nombre, 'cantidad' => Cantidad::exigir($productos[$i['producto_id']], $i['cantidad']),
                'costo' => (float) ($i['costo_unitario'] ?? $productos[$i['producto_id']]->precio_compra),
            ], $data['items']),
        ]);

        return response()->json($pedido->load('proveedor:id,nombre,telefono'), 201);
    }

    /** POST /api/inventario/pedidos-proveedor/{pedido}/recibir {items: [{producto_id, cantidad, costo_unitario?}], actualizar_costo?} */
    public function recibir(Request $request, int $pedido, MercadoLibreService $meli)
    {
        $this->puedeSurtir($request);
        $pedido = $this->applySucursalScope(PedidoProveedor::query())->findOrFail($pedido);
        $data = $request->validate(['actualizar_costo' => ['nullable', 'boolean']] + $this->reglasItems(0));

        $items = array_values(array_filter($data['items'], fn ($i) => $i['cantidad'] > 0));
        abort_if(! $items, 422, 'Escribe cuántas piezas llegaron. Si no llegó nada, cancela el pedido.');
        $ids = array_map('intval', array_column($items, 'producto_id'));
        abort_if(array_diff($ids, array_column($pedido->items, 'producto_id')), 422, 'Ese producto no está en el pedido. Agrégalo desde Surtir mercancía.');
        abort_if(Producto::whereIn('id', $ids)->count() !== count($ids), 422, 'Uno de los productos se eliminó del catálogo. Ponlo en 0 para continuar.');

        $pedido = $this->compras->recibir($pedido, $items, (bool) ($data['actualizar_costo'] ?? false), $request->user()->id);
        $meli->syncExistencias($ids);

        return response()->json($pedido);
    }

    /** POST /api/inventario/pedidos-proveedor/{pedido}/cancelar */
    public function cancelar(Request $request, int $pedido)
    {
        $this->puedeSurtir($request);
        // En un solo UPDATE: si alguien lo recibe al mismo tiempo, no se pisa.
        $hecho = $this->applySucursalScope(PedidoProveedor::whereKey($pedido))->where('estado', 'pendiente')->update(['estado' => 'cancelado']);
        abort_if(! $hecho, 422, 'Ese pedido ya no está pendiente.');

        return response()->json(['message' => 'Pedido cancelado']);
    }

    /** GET /api/inventario/negados — lo que pidieron y no había. */
    public function negados(Request $request)
    {
        abort_unless($request->user()->canAny(['ver productos', 'registrar entradas', 'gestionar productos']), 403, 'No tienes permiso para ver los productos negados.');

        return response()->json($this->compras->negados($this->sucursalId()));
    }

    /** POST /api/inventario/negados {producto_id? | nombre, piezas} — lo anota quien atiende en la caja. */
    public function anotarNegado(Request $request)
    {
        abort_unless($request->user()->canAny(['realizar ventas', 'registrar entradas', 'gestionar productos']), 403, 'No tienes permiso para anotar productos negados.');
        $data = $request->validate([
            'producto_id' => ['nullable', 'integer'],
            'nombre'      => ['required_without:producto_id', 'nullable', 'string', 'max:150'],
            'piezas'      => ['required', 'integer', 'min:1', 'max:1000'],
        ], ['nombre.required_without' => 'Escribe qué producto te pidieron.']);

        $productos = $this->applySucursalScope(Producto::where('es_kit', false));
        $producto = ! empty($data['producto_id'])
            ? $productos->find($data['producto_id'])
            // Escrito a mano, pero igual a uno del catálogo: se liga para que salga con su proveedor y costo.
            : $productos->whereRaw('LOWER(nombre) = ?', [mb_strtolower(trim($data['nombre']))])->first();
        abort_if(! empty($data['producto_id']) && ! $producto, 422, 'Ese producto ya no existe o es un kit. Anota la pieza que faltó.');

        return response()->json($this->compras->anotarNegado($producto, $data['nombre'] ?? '', $data['piezas'], $this->sucursalId(), $request->user()->id), 201);
    }

    /** POST /api/inventario/negados/{negado}/quitar — ya no hace falta comprarlo. */
    public function quitarNegado(Request $request, int $negado)
    {
        $this->puedeSurtir($request);
        $this->applySucursalScope(ProductoNegado::pendientes())->findOrFail($negado)->update(['cerrado_at' => now()]);

        return response()->json(['message' => 'Quitado de la lista']);
    }

    /** POST /api/inventario/negados/lista {negados: [{id, veces}]} — salieron en el Excel de compra. */
    public function negadosEnLista(Request $request)
    {
        $this->puedeSurtir($request);
        $this->compras->negadosEnLista($this->validarNegados($request), $this->sucursalId());

        return response()->json(['message' => 'Lista guardada']);
    }

    /** POST /api/inventario/negados/surtir {negados: [{id, veces}]} — ya los trajeron; no mueve existencias. */
    public function surtirNegados(Request $request)
    {
        $this->puedeSurtir($request);

        return response()->json(['quitados' => $this->compras->surtirNegados($this->validarNegados($request), $this->sucursalId())]);
    }

    private function validarNegados(Request $request): array
    {
        return $request->validate([
            'negados'         => ['required', 'array', 'max:2000'],
            'negados.*.id'    => ['required', 'integer'],
            'negados.*.veces' => ['required', 'integer', 'min:1'],
        ], ['negados.required' => 'Elige al menos un producto.'])['negados'];
    }

    private function puedeSurtir(Request $request): void
    {
        abort_unless($request->user()->canAny(['registrar entradas', 'gestionar productos']), 403, 'No tienes permiso para surtir mercancía.');
    }

    private function reglasItems(int $minimo): array
    {
        return [
            'items'                  => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.producto_id'    => ['required', 'integer', 'distinct'],
            'items.*.cantidad'       => ['required', 'numeric', $minimo ? 'gt:0' : 'min:0', 'max:100000'],
            'items.*.costo_unitario' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ];
    }
}
