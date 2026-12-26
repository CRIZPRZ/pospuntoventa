<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesBySucursal;
use App\Http\Controllers\Controller;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Services\MercadoLibreService;
use App\Services\TicketCompraService;
use App\Services\TicketIa\LectorTicket;
use App\Services\TicketIa\TicketIaException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Inventario → Surtir desde foto del ticket del proveedor.
 *  POST /api/inventario/ticket/leer       fotos[] (+ proveedor_id) → renglones con producto emparejado / sugerencias
 *  POST /api/inventario/ticket/confirmar  renglones revisados → productos nuevos + códigos aprendidos + entrada
 */
class TicketCompraController extends Controller
{
    use ScopesBySucursal;

    public function __construct(private TicketCompraService $tickets, private MercadoLibreService $meli)
    {
    }

    public function leer(Request $request, LectorTicket $lector)
    {
        abort_unless($request->user()->canAny(['registrar entradas', 'gestionar productos']), 403, 'No tienes permiso para registrar entradas de mercancía.');

        $data = $request->validate([
            'fotos'        => ['required', 'array', 'min:1', 'max:4'],
            'fotos.*'      => ['required', 'file', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:10240'],
            'proveedor_id' => ['nullable', 'integer'],
        ], [
            'fotos.required' => 'Sube la foto del ticket.',
            'fotos.max'      => 'Sube máximo 4 fotos del mismo ticket.',
            'fotos.*.mimes'  => 'La foto debe ser JPG, PNG, WEBP o HEIC.',
            'fotos.*.max'    => 'Cada foto debe pesar máximo 10 MB.',
        ]);

        $proveedorId = $this->proveedorValido($data['proveedor_id'] ?? null);
        @set_time_limit(120); // la lectura con IA puede tardar más que el límite default de PHP

        try {
            $leido = $lector->leer($data['fotos']);
        } catch (TicketIaException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (!$leido['lineas']) {
            return response()->json(['message' => 'No se encontraron productos en la foto. Toma la foto de frente, con buena luz y que se vea completo.'], 422);
        }

        $lineas = $this->tickets->emparejar($leido['lineas'], $proveedorId, $this->sucursalId());

        return response()->json([
            'proveedor_leido' => $leido['proveedor'],
            'lineas'          => $lineas,
            'cuadre'          => TicketCompraService::cuadre($leido['lineas'], $leido['total'], $leido['total_articulos']),
        ]);
    }

    public function confirmar(Request $request)
    {
        abort_unless($request->user()->canAny(['registrar entradas', 'gestionar productos']), 403, 'No tienes permiso para registrar entradas de mercancía.');

        $data = $request->validate([
            'proveedor_id'                  => ['nullable', 'integer'],
            'nota'                          => ['nullable', 'string', 'max:500'],
            'actualizar_costo'              => ['nullable', 'boolean'],
            'categoria_id'                  => ['nullable', 'integer'],
            'lineas'                        => ['required', 'array', 'min:1', 'max:500'],
            'lineas.*.producto_id'          => ['nullable', 'integer', 'required_without:lineas.*.nuevo'],
            'lineas.*.nuevo'                => ['nullable', 'array', 'required_without:lineas.*.producto_id'],
            'lineas.*.nuevo.nombre'         => ['required_with:lineas.*.nuevo', 'string', 'max:255'],
            'lineas.*.nuevo.precio'         => ['required_with:lineas.*.nuevo', 'numeric', 'min:0'],
            'lineas.*.nuevo.codigo_barras'  => ['nullable', 'string', 'max:255'],
            'lineas.*.nuevo.unidad'         => ['nullable', 'in:pieza,kg,litro,metro'],
            'lineas.*.nuevo.categoria_id'   => ['nullable', 'integer'],
            'lineas.*.nuevo.proveedor_id'   => ['nullable', 'integer'],
            'lineas.*.nuevo.marca_id'       => ['nullable', 'integer'],
            'lineas.*.nuevo.marca'          => ['nullable', 'string', 'max:255'],
            'lineas.*.cantidad'             => ['required', 'numeric', 'gt:0', 'max:100000'],
            'lineas.*.costo_unitario'       => ['nullable', 'numeric', 'min:0'],
            'lineas.*.precio_venta'         => ['nullable', 'numeric', 'min:0'],
            'lineas.*.categoria_id'         => ['nullable', 'integer'],
            'lineas.*.marca_id'             => ['nullable', 'integer'],
            'lineas.*.codigo_ticket'        => ['nullable', 'string', 'max:255'],
            'lineas.*.descripcion_ticket'   => ['nullable', 'string', 'max:255'],
        ], [
            'lineas.required'                      => 'No hay renglones para guardar.',
            'lineas.*.producto_id.required_without' => 'Cada renglón debe ligarse a un producto o marcarse como nuevo.',
            'lineas.*.nuevo.nombre.required_with'  => 'Escribe el nombre del producto nuevo.',
            'lineas.*.nuevo.precio.required_with'  => 'Escribe el precio de venta del producto nuevo.',
        ]);

        $hayNuevos = collect($data['lineas'])->contains(fn ($l) => empty($l['producto_id']) && !empty($l['nuevo']));
        if ($hayNuevos && !$request->user()->can('gestionar productos')) {
            return response()->json(['message' => 'No tienes permiso para dar de alta productos nuevos. Pide a un supervisor que los cree o liga cada renglón a un producto existente.'], 403);
        }
        $cambiaPrecios = collect($data['lineas'])->contains(fn ($l) => !empty($l['producto_id']) && isset($l['precio_venta']));
        if ($cambiaPrecios && !$request->user()->can('gestionar productos')) {
            return response()->json(['message' => 'No tienes permiso para cambiar precios de venta.'], 403);
        }
        $cambiaCatalogo = collect($data['lineas'])->contains(fn ($l) => !empty($l['producto_id'])
            && (array_key_exists('categoria_id', $l) || array_key_exists('marca_id', $l)));
        if ($cambiaCatalogo && !$request->user()->can('gestionar productos')) {
            return response()->json(['message' => 'No tienes permiso para cambiar la categoría o marca de los productos.'], 403);
        }

        $proveedorId = $this->proveedorValido($data['proveedor_id'] ?? null);
        $provs = collect($data['lineas'])->pluck('nuevo.proveedor_id')->filter()->unique();
        if ($provs->isNotEmpty() && Proveedor::whereIn('id', $provs)->count() !== $provs->count()) {
            return response()->json(['message' => 'El proveedor no existe.'], 422);
        }

        $marcas = collect($data['lineas'])->pluck('nuevo.marca_id')->merge(collect($data['lineas'])->pluck('marca_id'))->filter()->unique();
        if ($marcas->isNotEmpty() && \App\Models\Marca::whereIn('id', $marcas)->count() !== $marcas->count()) {
            return response()->json(['message' => 'La marca no existe.'], 422);
        }

        // Productos y categorías siempre del tenant (scope global).
        $ids = collect($data['lineas'])->pluck('producto_id')->filter()->unique();
        if ($ids->isNotEmpty() && Producto::whereIn('id', $ids)->count() !== $ids->count()) {
            return response()->json(['message' => 'Uno o más productos no existen.'], 422);
        }
        $cats = collect($data['lineas'])->pluck('nuevo.categoria_id')->merge(collect($data['lineas'])->pluck('categoria_id'))
            ->push($data['categoria_id'] ?? null)->filter()->unique();
        if ($cats->isNotEmpty() && Categoria::whereIn('id', $cats)->count() !== $cats->count()) {
            return response()->json(['message' => 'La categoría no existe.'], 422);
        }

        $r = $this->tickets->confirmar(
            $data['lineas'],
            $proveedorId,
            ($data['nota'] ?? null) ?: 'Surtido desde foto del ticket',
            (bool) ($data['actualizar_costo'] ?? false),
            $request->user()->id,
            $data['categoria_id'] ?? null,
        );

        Producto::with('mercadoLibre')->whereIn('id', $ids)->whereHas('mercadoLibre')->get()
            ->each(function ($producto) {
                try {
                    $this->meli->syncProductData($producto);
                } catch (\Throwable $e) {
                    Log::warning('No se pudo sincronizar con Mercado Libre tras una entrada por ticket', ['producto_id' => $producto->id, 'message' => $e->getMessage()]);
                }
            });

        return response()->json([
            'entrada'    => $r['entrada'],
            'creados'    => $r['creados'],
            'aprendidos' => $r['aprendidos'],
        ], 201);
    }

    private function proveedorValido(?int $id): ?int
    {
        if (!$id) {
            return null;
        }
        abort_unless(Proveedor::whereKey($id)->exists(), 422, 'El proveedor no existe.');
        return $id;
    }
}
