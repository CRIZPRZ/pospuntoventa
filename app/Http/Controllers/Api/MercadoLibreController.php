<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Producto;
use App\Jobs\ProcesarAvisoMercadoLibre;
use App\Models\MeliOrden;
use App\Models\MercadoLibreConfig;
use App\Models\ProductoMeli;
use App\Models\ProductoMeliKit;
use App\Services\MercadoLibreService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;

class MercadoLibreController extends Controller
{
    protected MercadoLibreService $meliService;

    public function __construct(MercadoLibreService $meliService)
    {
        $this->meliService = $meliService;
    }

    // ==================== Config ====================

    public function config()
    {
        $config = MercadoLibreConfig::first();

        return response()->json([
            'connected' => $this->meliService->isConnected(),
            'app_central' => MercadoLibreService::appCentral(),
            // Sin aplicación de EventPOS, el negocio usa la suya.
            'client_id' => $config?->client_id,
            'callback_url' => $config?->callback_url ?: MercadoLibreService::urlRegreso(),
            'webhook_url' => rtrim((string) config('app.url'), '/') . '/api/mercado-libre/webhook',
            'site_id' => $config->site_id ?? 'MLM',
            'seller_id' => $config?->seller_id,
            'seller_name' => $config?->seller_name,
            'error' => $config?->error,
            'token_valid' => (bool) $config?->hasValidToken(),
            'auto_sync_stock' => $config->auto_sync_stock ?? true,
            'conectado_at' => $config?->conectado_at,
            'ordenes_revisadas_at' => $config?->ordenes_revisadas_at,
            'total_published' => ProductoMeli::where('status', 'active')->count(),
        ]);
    }

    public function saveConfig(Request $request)
    {
        $data = $request->validate([
            'client_id' => 'nullable|string|max:255',
            'client_secret' => 'nullable|required_with:client_id|string|max:255',
            'callback_url' => 'nullable|url|max:255',
            'auto_sync_stock' => 'boolean',
        ]);
        if (MercadoLibreService::appCentral()) {
            unset($data['client_id'], $data['client_secret'], $data['callback_url']);
        }
        $config = MercadoLibreConfig::firstOrNew();
        $antes = (bool) $config->auto_sync_stock;
        $config->fill($data)->save();
        // Al volver a encender el envío, Mercado Libre se quedó con existencias viejas.
        if (! $antes && $config->auto_sync_stock && $config->active) {
            (new MercadoLibreService($config))->syncAllStock();
        }

        return response()->json(['message' => 'Configuración guardada']);
    }

    // ==================== OAuth ====================

    public function authUrl(Request $request)
    {
        try {
            return response()->json(['auth_url' => $this->meliService->getAuthUrl((int) $request->user()->empresa_id)]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Regreso de Mercado Libre: sin sesión. El negocio sale de `state`, de un solo uso. */
    public function callback(Request $request)
    {
        $pantalla = config('app.frontend_url') . '/mercadolibre';
        if (! $request->filled('code')) {
            return redirect($pantalla . '?error=' . urlencode('No se autorizó la conexión.'));
        }
        try {
            MercadoLibreService::conectar((string) $request->input('code'), (string) $request->input('state'));

            return redirect($pantalla . '?connected=1');
        } catch (\RuntimeException $e) {
            return redirect($pantalla . '?error=' . urlencode($e->getMessage()));
        } catch (\Throwable $e) {
            Log::error('ml.callback_error', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return redirect($pantalla . '?error=' . urlencode('No se pudo conectar. Intenta de nuevo.'));
        }
    }

    /** Se conservan las ligas y la cuenta: al reconectar la misma todo sigue igual. */
    public function disconnect()
    {
        MercadoLibreConfig::first()?->update(['active' => false, 'access_token' => null, 'refresh_token' => null, 'token_expires_at' => null, 'error' => null]);

        return response()->json(['message' => 'Desconectado de Mercado Libre']);
    }

    // ==================== Ventas ====================

    public function ordenes(Request $request)
    {
        // Últimos 30 días. La ganancia solo cuenta lo ligado: sin producto no se conoce su costo.
        $mes = MeliOrden::whereNotNull('descontada_at')->whereNull('regresada_at')->where('status', 'paid')
            ->where('fecha', '>=', now()->subDays(30))->get(['total', 'comision', 'items']);
        $completas = $mes->filter(fn ($o) => collect($o->items)->every(fn ($i) => $i['piezas'] !== []));
        $costo = $completas->sum(fn ($o) => collect($o->items)->flatMap(fn ($i) => $i['piezas'])->sum(fn ($p) => $p['cantidad'] * ($p['costo'] ?? 0)));

        return response()->json(MeliOrden::latest('fecha')->latest('id')->paginate(min(100, max(1, $request->integer('per_page', 20))))->toArray() + [
            'resumen' => [
                'ventas' => $mes->count(), 'vendido' => round($mes->sum('total'), 2), 'comision' => round($mes->sum('comision'), 2),
                'ganancia' => round($completas->sum('total') - $completas->sum('comision') - $costo, 2),
                'sin_costo' => $mes->count() - $completas->count(),
            ],
        ]);
    }

    /** Traer ahora las ventas nuevas sin esperar el aviso. */
    public function revisar()
    {
        if (! $this->meliService->isConnected()) {
            return response()->json(['message' => 'Mercado Libre no está conectado'], 422);
        }
        try {
            return response()->json(['revisadas' => $this->meliService->revisarOrdenes()]);
        } catch (\Throwable $e) {
            Log::error('ml.revisar_error', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return response()->json(['message' => 'No se pudieron traer las ventas. Intenta en un minuto.'], 422);
        }
    }

    // ==================== Products ====================

    public function publish(Producto $producto, Request $request)
    {
        abort_if((bool) $producto->es_kit, 422, 'Los kits todavía no se pueden publicar en Mercado Libre.');
        if (!$this->meliService->isConnected()) {
            return response()->json(['message' => 'Mercado Libre no está conectado'], 400);
        }

        $existing = ProductoMeli::where('producto_id', $producto->id)->first();
        if ($existing) {
            return response()->json(['message' => 'Este producto ya está publicado en ML', 'item_id' => $existing->meli_item_id], 422);
        }

        $data = $request->validate([
            'title' => 'nullable|string|min:10|max:60',
            'description' => 'nullable|string',
            'category_id' => 'required|string',
            'price_usd' => 'nullable|numeric|min:0',
            'price' => 'nullable|numeric|min:0',
            'currency_id' => 'nullable|string|in:MXN,BRL,ARS,CLP,COP,UYU,PEN',
            'available_quantity' => 'nullable|integer|min:0',
            'listing_type_id' => 'nullable|string|in:gold_special,gold_pro,gold',
            'condition' => 'nullable|string|in:new,used',
            'free_shipping' => 'boolean',
            'brand' => 'nullable|string|min:2',
            'model' => 'nullable|string|min:1|max:255',
            'gtin' => 'nullable|regex:/^[0-9]{8,14}$/',
            'attributes' => 'nullable|array',
            'attributes.*.id' => 'required_with:attributes|string',
            'attributes.*.value_id' => 'nullable|string',
            'attributes.*.value_name' => 'nullable|string',
        ]);

        if (empty($producto->imagenes) && empty($producto->imagen)) {
            return response()->json([
                'message' => 'Revisa los campos marcados.',
                'errors' => [
                    'images' => ['Agrega al menos una imagen al producto antes de publicarlo en Mercado Libre.'],
                ],
            ], 422);
        }

        $submittedAttributes = collect($data['attributes'] ?? [])
            ->filter(fn ($attribute) => !empty($attribute['id']))
            ->keyBy(fn ($attribute) => strtoupper((string) $attribute['id']));

        $requiredAttributeErrors = [];
        foreach ($this->meliService->getCategoryAttributes($data['category_id']) as $attribute) {
            $tags = $attribute['tags'] ?? [];
            $isRequired = ($tags['required'] ?? false) || ($tags['catalog_required'] ?? false);
            $isHidden = ($tags['hidden'] ?? false) || ($tags['read_only'] ?? false);
            if (!$isRequired || $isHidden || empty($attribute['id'])) {
                continue;
            }

            $attributeId = strtoupper((string) $attribute['id']);
            $submitted = $submittedAttributes->get($attributeId);
            $hasValue = !empty($submitted['value_id']) || trim((string) ($submitted['value_name'] ?? '')) !== '';
            if (!$hasValue) {
                $requiredAttributeErrors["attributes.{$attributeId}"] = [($attribute['name'] ?? $attributeId) . ' es obligatorio para esta categoría.'];
            }
        }

        if (!empty($requiredAttributeErrors)) {
            return response()->json([
                'message' => 'Revisa los atributos requeridos de Mercado Libre.',
                'errors' => $requiredAttributeErrors,
            ], 422);
        }

        // Title must be at least 10 chars and include brand/model/category keywords
        $title = $data['title'] ?? '';
        if (strlen($title) < 10) {
            return response()->json([
                'message' => 'Revisa los campos marcados.',
                'errors' => [
                    'title' => ['El título debe tener al menos 10 caracteres. Incluye marca, modelo o categoría.'],
                ],
            ], 422);
        }

        // Title should not be too generic - check for brand inclusion
        $brandLower = strtolower($data['brand'] ?? '');
        $titleLower = strtolower($title);
        
        // If title is short (10-25 chars), it must contain the brand or specific keywords
        if (strlen($title) < 25 && $brandLower && !str_contains($titleLower, $brandLower)) {
            return response()->json([
                'message' => 'Revisa los campos marcados.',
                'errors' => [
                    'title' => ['El título debe incluir la marca "' . $data['brand'] . '"'],
                ],
            ], 422);
        }

        // Validate GTIN format if provided
        if (!empty($data['gtin']) && !preg_match('/^[0-9]{8,14}$/', $data['gtin'])) {
            return response()->json([
                'message' => 'Revisa los campos marcados.',
                'errors' => [
                    'gtin' => ['El código de barras (GTIN) debe tener entre 8 y 14 dígitos numéricos.'],
                ],
            ], 422);
        }

        // Check for generic single words as title
        $genericTitles = ['producto', 'articulo', 'cosa', 'item', 'objeto', 'nuevo'];
        if (in_array($titleLower, $genericTitles)) {
            return response()->json([
                'message' => 'Revisa los campos marcados.',
                'errors' => [
                    'title' => ['El título es muy genérico. Incluye el nombre del producto, marca y modelo.'],
                ],
            ], 422);
        }

        try {
            // Accept 'price' as alternative to 'price_usd'
        if (!isset($data['price_usd']) && isset($data['price'])) {
            $data['price_usd'] = $data['price'];
        }
        $result = $this->meliService->publishItem($producto, $data);

            return response()->json([
                'message' => 'Producto publicado',
                'item_id' => $result['id'],
                'permalink' => $result['permalink'] ?? '',
            ], 201);
        } catch (\Throwable $e) {
            if (str_contains(strtolower($e->getMessage()), 'imagen')) {
                return response()->json([
                    'message' => 'Revisa los campos marcados.',
                    'errors' => [
                        'images' => [$e->getMessage()],
                    ],
                ], 422);
            }

            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    public function syncStock(Producto $producto)
    {
        if (!$this->meliService->isConnected()) {
            return response()->json(['message' => 'Mercado Libre no está conectado'], 400);
        }

        abort_unless(MercadoLibreService::publicacionesDe($producto->id)->exists(), 404, 'Este producto no está ligado a Mercado Libre.');
        if (! $this->meliService->updateStock($producto)) {
            return response()->json(['message' => 'Mercado Libre no aceptó la existencia. Revisa que la publicación siga activa.'], 422);
        }

        return response()->json(['message' => 'Stock sincronizado']);
    }

    public function syncPrice(Producto $producto, Request $request)
    {
        if (!$this->meliService->isConnected()) {
            return response()->json(['message' => 'Mercado Libre no está conectado'], 400);
        }

        $data = $request->validate([
            'price' => 'required|numeric|min:1',
        ], ['price.required' => 'Escribe el precio.']);

        abort_unless(ProductoMeli::where('producto_id', $producto->id)->exists(), 404, 'Este producto no está ligado a Mercado Libre.');
        if (! $this->meliService->updatePrice($producto, (float) $data['price'])) {
            return response()->json(['message' => 'Mercado Libre no aceptó el precio. Revisa que la publicación siga activa.'], 422);
        }

        return response()->json(['message' => 'Precio sincronizado']);
    }

    public function pause(Producto $producto)
    {
        if (!$this->meliService->isConnected()) {
            return response()->json(['message' => 'Mercado Libre no está conectado'], 400);
        }

        if (! $this->meliService->pauseItem($producto)) {
            return response()->json(['message' => 'Mercado Libre no aceptó pausar la publicación.'], 422);
        }
        return response()->json(['message' => 'Publicación pausada']);
    }

    public function reactivate(Producto $producto)
    {
        if (!$this->meliService->isConnected()) {
            return response()->json(['message' => 'Mercado Libre no está conectado'], 400);
        }

        abort_if((ProductoMeli::where('producto_id', $producto->id)->first()?->stockDisponible() ?? 0) < 1, 422, 'No hay existencias: súrtelo y la publicación se reactiva sola.');
        if (! $this->meliService->reactivateItem($producto)) {
            return response()->json(['message' => 'Mercado Libre no aceptó reactivar la publicación.'], 422);
        }
        return response()->json(['message' => 'Publicación reactivada']);
    }

    public function unlink(Producto $producto)
    {
        ProductoMeli::where('producto_id', $producto->id)->delete();
        return response()->json(['message' => 'Desvinculado de ML']);
    }

    // ==================== Bulk ====================

    public function syncAllStock()
    {
        if (!$this->meliService->isConnected()) {
            return response()->json(['message' => 'Mercado Libre no está conectado'], 400);
        }

        return response()->json(['synced' => $this->meliService->syncAllStock(), 'errors' => 0]);
    }

    // ==================== Categories ====================

    public function searchCategories(Request $request)
    {
        $query = $request->input('q');
        if (!$query) {
            return response()->json(['message' => 'Query requerida'], 400);
        }

        $results = $this->meliService->searchCategories($query);
        return response()->json($results);
    }

    public function getSiteCategories()
    {
        if (request()->boolean('debug')) {
            return response()->json($this->meliService->getSiteCategoriesDebug());
        }

        $results = $this->meliService->getSiteCategories();
        return response()->json($results);
    }

    public function getCategoryChildren($categoryId)
    {
        $results = $this->meliService->getCategoryChildren($categoryId);
        return response()->json($results);
    }

    public function getCategoryInfo($categoryId)
    {
        $result = $this->meliService->getCategoryInfo($categoryId);
        return response()->json($result);
    }

    public function getCategoryAttributes($categoryId)
    {
        $result = $this->meliService->getCategoryAttributes($categoryId);
        return response()->json($result);
    }

    // ==================== Webhook ====================

    /**
     * Público. Mercado Libre espera respuesta inmediata y repite el aviso si no la recibe: aquí solo se encola.
     * Los datos no se creen del aviso, se piden a su API con la cuenta del negocio.
     */
    public function webhook(Request $request)
    {
        $vendedor = (int) $request->input('user_id');
        if ($vendedor && preg_match('#^/(orders|items)/([A-Z]{0,4}\d+)$#', (string) $request->input('resource'), $m)
            && MercadoLibreConfig::deVendedor($vendedor)) {
            ProcesarAvisoMercadoLibre::dispatch($vendedor, $m[1], $m[2]);
        }

        return response()->json(['ok' => true]);
    }

    // ==================== ML Product info ====================

    public function productInfo(Producto $producto)
    {
        $meli = ProductoMeli::with('producto')->where('producto_id', $producto->id)->first();

        if (!$meli) {
            return response()->json(['published' => false]);
        }

        // Fetch live data from ML
        try {
            $itemData = $this->meliService->getItem($meli->meli_item_id);
            $liveStatus = $itemData['status'] ?? $meli->status;

            if ($liveStatus !== $meli->status) {
                $meli->update([
                    'status' => $liveStatus,
                    'last_sync_at' => now(),
                ]);
            }

            return response()->json([
                'published' => true,
                'item_id' => $meli->meli_item_id,
                'status' => $liveStatus,
                'sub_status' => $itemData['sub_status'] ?? [],
                'permalink' => $itemData['permalink'] ?? '',
                'price_usd' => $itemData['price'] ?? $meli->price_usd,
                'available_quantity' => $itemData['available_quantity'] ?? 0,
                'sold_quantity' => $itemData['sold_quantity'] ?? 0,
                'listing_type' => $itemData['listing_type_id'] ?? '',
                'last_sync' => $meli->fresh()->last_sync_at,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'published' => true,
                'item_id' => $meli->meli_item_id,
                'status' => $meli->status,
                'last_sync' => $meli->last_sync_at,
                'error' => 'No se pudo obtener info en vivo',
            ]);
        }
    }

    public function productsMeli(Request $request)
    {
        $query = ProductoMeli::with('producto')
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return response()->json($query->paginate($request->integer('per_page', 50)));
    }

    public function misPublicaciones(Request $request)
    {
        if (!$this->meliService->isConnected()) {
            return response()->json(['message' => 'No conectado a Mercado Libre'], 400);
        }

        $offset = (int) $request->get('offset', 0);
        $limit = (int) $request->get('limit', 50);

        try {
            $data = $this->meliService->getMisPublicaciones($offset, $limit);
            return response()->json($data);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    public function importarProductos(Request $request)
    {
        if (!$this->meliService->isConnected()) {
            return response()->json(['message' => 'No conectado a Mercado Libre'], 400);
        }

        $data = $request->validate([
            'meli_item_ids' => 'required|array|min:1',
            'meli_item_ids.*' => 'required|string',
            'ligas' => 'nullable|array',
            'ligas.*' => ['nullable', 'integer', Rule::exists('productos', 'id')->where('empresa_id', $request->user()->empresa_id)->whereNull('deleted_at')],
        ]);

        try {
            $result = $this->meliService->importarProductos($data['meli_item_ids'], $data['ligas'] ?? []);
            return response()->json([
                'message' => count($result['importados']) . ' producto(s) importados',
                'importados' => $result['importados'],
                'errores' => $result['errores'],
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    // ==================== Kits ====================

    public function getKitComponentes(ProductoMeli $productoMeli)
    {
        $componentes = $productoMeli->kits()->with('producto:id,nombre,stock,precio')->get()
            ->map(fn($k) => [
                'id' => $k->id,
                'producto_id' => $k->producto_id,
                'nombre' => $k->producto?->nombre,
                'stock' => $k->producto?->stock,
                'precio' => $k->producto?->precio,
                'cantidad' => $k->cantidad,
            ]);

        return response()->json([
            'es_kit' => $productoMeli->esKit(),
            'stock_disponible' => $productoMeli->stockDisponible(),
            'componentes' => $componentes,
        ]);
    }

    public function setKitComponentes(Request $request, ProductoMeli $productoMeli)
    {
        $data = $request->validate([
            'componentes' => 'required|array|min:1',
            'componentes.*.producto_id' => ['required', 'integer', 'distinct', Rule::exists('productos', 'id')->where('empresa_id', $request->user()->empresa_id)],
            'componentes.*.cantidad' => 'required|integer|min:1',
        ]);

        try {
            $this->meliService->setKitComponentes($productoMeli, $data['componentes']);
            return response()->json([
                'message' => 'Kit actualizado',
                'stock_disponible' => $productoMeli->fresh()->stockDisponible(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    public function deleteKitComponentes(ProductoMeli $productoMeli)
    {
        $productoMeli->kits()->delete();
        return response()->json(['message' => 'Kit eliminado']);
    }
}
