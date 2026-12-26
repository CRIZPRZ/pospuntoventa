<?php

namespace App\Services;

use App\Jobs\SubirExistenciaMercadoLibre;
use App\Models\MeliOrden;
use App\Models\MercadoLibreConfig;
use App\Models\Producto;
use App\Models\ProductoMeli;
use App\Models\ProductoMeliKit;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MercadoLibreService
{
    const BASE_URL = 'https://api.mercadolibre.com';
    const AUTH_URL = 'https://auth.mercadolibre.com';
    const TOKEN_TTL_SECONDS = 21600; // 6 hours

    /** Sin negocio no hay cuenta: nunca tomar "la primera", sería la de otro. */
    public function __construct(protected ?MercadoLibreConfig $config = null)
    {
        if ($this->config === null && app()->bound('tenant_id') && app('tenant_id')) {
            $this->config = MercadoLibreConfig::first();
        }
    }

    /** Ejecuta algo a nombre de un negocio fuera de una petición (avisos, colas, tareas programadas). */
    public static function enNegocio(MercadoLibreConfig $config, callable $fn): mixed
    {
        $previo = app()->bound('tenant_id') ? app('tenant_id') : null;
        app()->instance('tenant_id', $config->empresa_id);
        try {
            return $fn(new self($config));
        } finally {
            $previo === null ? app()->forgetInstance('tenant_id') : app()->instance('tenant_id', $previo);
        }
    }

    public function isConnected(): bool
    {
        return $this->config && $this->config->active && $this->config->access_token;
    }

    // ==================== OAuth ====================

    /** La aplicación de EventPOS está configurada en .env: el negocio se conecta con un botón. */
    public static function appCentral(): bool
    {
        return filled(config('services.mercadolibre.client_id')) && filled(config('services.mercadolibre.client_secret'));
    }

    public static function urlRegreso(): string
    {
        return config('services.mercadolibre.callback_url') ?: rtrim((string) config('app.url'), '/') . '/api/mercado-libre/callback';
    }

    /**
     * Enlace para autorizar. `state` es de un solo uso y dice qué negocio lo pidió: el regreso de
     * Mercado Libre no trae sesión.
     */
    public function getAuthUrl(int $empresaId): string
    {
        if (self::appCentral()) {
            [$cliente, $regreso] = [config('services.mercadolibre.client_id'), self::urlRegreso()];
        } elseif ($this->config?->client_id && $this->config->client_secret) {
            [$cliente, $regreso] = [$this->config->client_id, $this->config->callback_url ?: self::urlRegreso()];
        } else {
            throw new \RuntimeException('Falta configurar la aplicación de Mercado Libre. Contacta a soporte.');
        }
        $state = Str::random(48);
        Cache::put("ml_oauth_{$state}", ['empresa_id' => $empresaId, 'central' => self::appCentral(), 'regreso' => $regreso], now()->addMinutes(20));

        return 'https://auth.mercadolibre.com.mx/authorization?' . http_build_query([
            'response_type' => 'code', 'client_id' => $cliente, 'redirect_uri' => $regreso, 'state' => $state,
        ]);
    }

    /** Termina la conexión. Los mensajes de las excepciones se le muestran al usuario. */
    public static function conectar(string $code, string $state): MercadoLibreConfig
    {
        $datos = $state !== '' ? Cache::pull("ml_oauth_{$state}") : null;
        if (! $datos) {
            throw new \RuntimeException('El enlace para conectar venció. Intenta de nuevo.');
        }
        $config = MercadoLibreConfig::withoutGlobalScopes()->where('empresa_id', $datos['empresa_id'])->first()
            ?? new MercadoLibreConfig(['empresa_id' => $datos['empresa_id'], 'auto_sync_stock' => true, 'site_id' => 'MLM']);
        $cliente = $datos['central']
            ? ['client_id' => config('services.mercadolibre.client_id'), 'client_secret' => config('services.mercadolibre.client_secret')]
            : ['client_id' => $config->client_id, 'client_secret' => $config->client_secret];

        $r = Http::asForm()->acceptJson()->timeout(15)->post(self::BASE_URL . '/oauth/token', $cliente + [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $datos['regreso'],
        ]);
        if ($r->failed() || ! $r->json('refresh_token')) {
            Log::error('ml.conectar_error', ['empresa' => $datos['empresa_id'], 'status' => $r->status(), 'error' => $r->json('error')]);
            throw new \RuntimeException($r->successful()
                ? 'La aplicación de Mercado Libre no tiene permiso para mantener la conexión. Contacta a soporte.'
                : 'Mercado Libre no aceptó la conexión. Intenta de nuevo.');
        }
        $yo = Http::withToken($r->json('access_token'))->acceptJson()->timeout(15)->get(self::BASE_URL . '/users/me');
        $vendedor = (int) $yo->json('id');
        if ($yo->failed() || ! $vendedor) {
            throw new \RuntimeException('No se pudo leer tu cuenta de Mercado Libre. Intenta de nuevo.');
        }

        $otra = MercadoLibreConfig::deVendedor($vendedor);
        if ($otra && $otra->empresa_id !== $config->empresa_id) {
            throw new \RuntimeException('Esa cuenta de Mercado Libre ya está conectada a otro negocio.');
        }
        // Las publicaciones ligadas son de la cuenta anterior: con otra cuenta no se podrían actualizar.
        if ($config->seller_id && (int) $config->seller_id !== $vendedor
            && ProductoMeli::withoutGlobalScopes()->where('empresa_id', $config->empresa_id)->exists()) {
            throw new \RuntimeException("Tus productos están ligados a la cuenta {$config->seller_name}. Conecta esa misma cuenta o desvincula primero los productos.");
        }

        $mismaCuenta = (int) $config->seller_id === $vendedor;
        $config->fill([
            'client_id' => $datos['central'] ? null : $config->client_id,
            'client_secret' => $datos['central'] ? null : $config->client_secret,
            'access_token' => $r->json('access_token'), 'refresh_token' => $r->json('refresh_token'),
            'token_expires_at' => now()->addSeconds((int) $r->json('expires_in', self::TOKEN_TTL_SECONDS)),
            'seller_id' => $vendedor, 'seller_name' => $yo->json('nickname'), 'site_id' => $yo->json('site_id', 'MLM'),
            'active' => true, 'error' => null,
            // Al reconectar la misma cuenta se revisan también las ventas del tiempo desconectado.
            'conectado_at' => $mismaCuenta && $config->conectado_at ? $config->conectado_at : now(),
            'ordenes_revisadas_at' => $mismaCuenta && $config->ordenes_revisadas_at ? $config->ordenes_revisadas_at : now(),
        ])->save();

        return $config;
    }

    /**
     * Renueva el acceso. El refresh_token es de un solo uso: con candado y releyendo, para que dos
     * procesos no gasten el mismo.
     */
    public function refreshToken(bool $forzar = false): bool
    {
        if (! $this->config?->refresh_token) {
            return false;
        }

        return Cache::lock("ml_token_{$this->config->id}", 30)->block(20, function () use ($forzar) {
            $antes = $this->config->access_token;
            $this->config->refresh();
            if (! $this->config->isTokenExpiringSoon() && (! $forzar || $this->config->access_token !== $antes)) {
                return true;
            }
            $propia = $this->config->client_id && $this->config->client_secret;
            $r = Http::asForm()->acceptJson()->timeout(15)->post(self::BASE_URL . '/oauth/token', [
                'grant_type' => 'refresh_token',
                'client_id' => $propia ? $this->config->client_id : config('services.mercadolibre.client_id'),
                'client_secret' => $propia ? $this->config->client_secret : config('services.mercadolibre.client_secret'),
                'refresh_token' => $this->config->refresh_token,
            ]);
            if ($r->successful()) {
                $this->config->update([
                    'access_token' => $r->json('access_token'), 'refresh_token' => $r->json('refresh_token'),
                    'token_expires_at' => now()->addSeconds((int) $r->json('expires_in', self::TOKEN_TTL_SECONDS)), 'error' => null,
                ]);

                return true;
            }
            Log::error('ml.token_error', ['empresa' => $this->config->empresa_id, 'status' => $r->status(), 'error' => $r->json('error')]);
            // Solo se desconecta si Mercado Libre dice que el permiso ya no vale, no por una falla pasajera.
            if ($r->json('error') === 'invalid_grant') {
                $this->config->update(['active' => false, 'error' => 'Mercado Libre pidió volver a conectar la cuenta.']);
            }

            return false;
        });
    }

    protected function api(): PendingRequest
    {
        return Http::withToken($this->getAccessToken())->acceptJson()->asJson()->timeout(20);
    }

    // ==================== Items ====================

    public function publishItem(Producto $producto, array $data = []): array
    {
        $this->ensureToken();

        $siteId = $this->config->site_id;
        $priceUsd = $data['price_usd'] ?? (float) $producto->precio;
        $listingType = $data['listing_type_id'] ?? 'gold_special';
        $availableQuantity = $data['available_quantity'] ?? $producto->stock;

        $description = $data['description'] ?? $producto->descripcion ?? null;

        $payload = [
            'title' => $data['title'] ?? $producto->nombre,
            'category_id' => $data['category_id'] ?? $this->guessCategory($producto),
            'price' => round($priceUsd, 2),
            'currency_id' => $data['currency_id'] ?? 'MXN',
            'available_quantity' => max(0, (int) $availableQuantity),
            'buying_mode' => 'buy_it_now',
            'listing_type_id' => $listingType,
            'condition' => $data['condition'] ?? 'new',
            'site_id' => $siteId,
        ];

        // Build attributes: category-specific values from the form plus legacy fallbacks.
        $attributes = [];
        if (!empty($data['attributes']) && is_array($data['attributes'])) {
            foreach ($data['attributes'] as $attribute) {
                if (empty($attribute['id'])) {
                    continue;
                }

                $payloadAttribute = ['id' => (string) $attribute['id']];
                if (!empty($attribute['value_id'])) {
                    $payloadAttribute['value_id'] = (string) $attribute['value_id'];
                }
                if (!empty($attribute['value_name'])) {
                    $payloadAttribute['value_name'] = (string) $attribute['value_name'];
                }

                if (isset($payloadAttribute['value_id']) || isset($payloadAttribute['value_name'])) {
                    $attributes[] = $payloadAttribute;
                }
            }
        }

        $hasAttribute = fn (string $id) => collect($attributes)->contains(fn ($attribute) => ($attribute['id'] ?? null) === $id);

        // BRAND: la del formulario de publicación; si no viene, la marca del producto en EventPOS.
        $brand = $data['brand'] ?? null;
        if (empty($brand)) {
            $brand = $producto->marca?->nombre;
        }
        if (!empty($brand)) {
            if (!$hasAttribute('BRAND')) {
                $attributes[] = ['id' => 'BRAND', 'value_name' => $brand];
            }
        }
        if (!empty($data['model'])) {
            if (!$hasAttribute('MODEL')) {
                $attributes[] = ['id' => 'MODEL', 'value_name' => $data['model']];
            }
        }
        if (!empty($data['gtin']) && !$hasAttribute('GTIN')) {
            $attributes[] = ['id' => 'GTIN', 'value_name' => $data['gtin']];
        }
        // Part number is required by ML
        $partNumber = $data['gtin'] ?? $producto->codigo_barras ?? $producto->sku ?? $producto->id;
        if ($partNumber && !$hasAttribute('PART_NUMBER')) {
            $attributes[] = ['id' => 'PART_NUMBER', 'value_name' => (string) $partNumber];
        }
        if (!empty($attributes)) {
            $payload['attributes'] = $attributes;
        }

        $pictures = $this->buildPicturesFromProduct($producto);
        if (!empty($pictures)) {
            $payload['pictures'] = $pictures;
        }

        // Shipping
        if ($data['free_shipping'] ?? false) {
            $payload['shipping'] = ['free_shipping' => true, 'mode' => 'me2'];
        }

        $response = Http::withToken($this->getAccessToken())
            ->asJson()
            ->post(self::BASE_URL . '/items', $payload);

        // Cuentas con el modelo nuevo de Mercado Libre: piden family_name y ellos arman el título.
        if ($response->failed() && str_contains($response->body(), 'family_name')) {
            $response = $this->api()->post(self::BASE_URL . '/items', ['family_name' => $payload['title']] + \Illuminate\Support\Arr::except($payload, ['title']));
        }
        if ($response->failed()) {
            throw new \Exception('Error al publicar: ' . json_encode($response->json()));
        }

        $result = $response->json();

        // Enviar descripción a Mercado Libre (endpoint separado)
        if ($description) {
            $itemId = $result['id'];
            $descResponse = Http::withToken($this->getAccessToken())
                ->asJson()
                ->post(self::BASE_URL . "/items/{$itemId}/description", [
                    'plain_text' => $description,
                ]);

            if ($descResponse->failed()) {
                Log::warning("No se pudo enviar la descripción para el ítem ML {$itemId}: " . $descResponse->body());
            }
        }

        ProductoMeli::create([
            'producto_id' => $producto->id,
            'meli_item_id' => $result['id'],
            'status' => $result['status'] ?? 'active',
            'listing_type_id' => $listingType,
            'price_usd' => $priceUsd,
            'published_at' => now(),
            'last_sync_at' => now(),
        ]);

        return $result;
    }

    /** Todas las publicaciones que dependen de la existencia de un producto: las suyas y los kits que lo llevan. */
    public static function publicacionesDe(int $productoId): \Illuminate\Database\Eloquent\Builder
    {
        return ProductoMeli::query()->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('producto_id', $productoId)->whereDoesntHave('kits'))
            ->orWhereHas('kits', fn ($q) => $q->where('producto_id', $productoId)));
    }

    /** Manda a Mercado Libre la existencia actual. false = alguna publicación no se pudo actualizar. */
    public function updateStock(Producto $producto): bool
    {
        $bien = true;
        foreach (self::publicacionesDe($producto->id)->get() as $pm) {
            $bien = $this->subirExistencia($pm) && $bien;
        }

        return $bien;
    }

    public function subirExistencia(ProductoMeli $pm): bool
    {
        // Mercado Libre pausa sola la publicación en 0 y la reactiva al volver a tener.
        return $this->actualizarItem($pm, ['available_quantity' => $pm->stockDisponible()]);
    }

    /** El precio de Mercado Libre es independiente del de la tienda: solo cambia cuando el negocio lo pide. */
    public function updatePrice(Producto $producto, float $precio): bool
    {
        // Un producto puede tener dos publicaciones con precio distinto: solo cambia la que se ve en pantalla.
        $pm = ProductoMeli::where('producto_id', $producto->id)->first();
        if (! $pm || ! $this->actualizarItem($pm, ['price' => round($precio, 2)])) {
            return false;
        }

        return $pm->update(['price_usd' => round($precio, 2)]);
    }

    private function actualizarItem(ProductoMeli $pm, array $datos): bool
    {
        $this->ensureToken();
        $r = $this->api()->put(self::BASE_URL . "/items/{$pm->meli_item_id}", $datos);
        if ($r->failed()) {
            Log::warning('ml.item_error', ['item' => $pm->meli_item_id, 'datos' => array_keys($datos), 'status' => $r->status(), 'error' => $r->json('message')]);

            // 5xx o límite de peticiones: vale la pena reintentar. Lo demás (publicación cerrada, en revisión) no cambiaría.
            if ($r->serverError() || $r->status() === 429) {
                $r->throw();
            }

            return false;
        }
        $pm->update(['status' => $r->json('status') ?? $pm->status, 'last_sync_at' => now()]);

        return true;
    }

    /** Fotos y descripción. Ni precio ni existencia: el precio es aparte y la existencia se manda sola. */
    public function syncContenido(Producto $producto, bool $fotos, bool $descripcion): void
    {
        $publicaciones = ProductoMeli::where('producto_id', $producto->id)->get();
        $pictures = $fotos && $publicaciones->isNotEmpty() ? $this->buildPicturesFromProduct($producto) : [];
        foreach ($publicaciones as $pm) {
            if ($pictures) {
                $this->actualizarItem($pm, ['pictures' => $pictures]);
            }
            if ($descripcion && $producto->descripcion) {
                $r = $this->api()->put(self::BASE_URL . "/items/{$pm->meli_item_id}/description?api_version=2", ['plain_text' => $producto->descripcion]);
                if ($r->failed()) {
                    Log::warning('ml.descripcion_error', ['item' => $pm->meli_item_id, 'status' => $r->status()]);
                }
            }
        }
    }

    public function pauseItem(Producto $producto): bool
    {
        $pm = ProductoMeli::where('producto_id', $producto->id)->first();

        return $pm && $this->actualizarItem($pm, ['status' => 'paused']);
    }

    public function reactivateItem(Producto $producto): bool
    {
        $pm = ProductoMeli::where('producto_id', $producto->id)->first();

        return $pm && $this->actualizarItem($pm, ['status' => 'active', 'available_quantity' => $pm->stockDisponible()]);
    }

    public function getItem(string $meliItemId): ?array
    {
        $this->ensureToken();

        $response = Http::withToken($this->getAccessToken())
            ->get(self::BASE_URL . "/items/{$meliItemId}");

        return $response->ok() ? $response->json() : null;
    }

    /** Vuelve a mandar la existencia de todo lo publicado, en segundo plano. Devuelve cuántos productos. */
    public function syncAllStock(): int
    {
        $ids = ProductoMeli::whereNotNull('producto_id')->distinct()->pluck('producto_id');
        $ids->each(fn ($id) => SubirExistenciaMercadoLibre::dispatch($this->config->empresa_id, $id));

        return $ids->count();
    }

    // ==================== Ventas de Mercado Libre ====================

    /**
     * La existencia que manda es la de EventPOS: un aviso de publicación solo actualiza su estado. Antes copiaba
     * la cantidad de Mercado Libre y podía borrar ventas de la tienda hechas al mismo tiempo.
     */
    public function procesarPublicacion(string $itemId): void
    {
        $pm = ProductoMeli::where('meli_item_id', $itemId)->first();
        $item = $pm ? $this->getItem($itemId) : null;
        if ($item) {
            $pm->update(['status' => $item['status'] ?? $pm->status, 'price_usd' => $item['price'] ?? $pm->price_usd]);
        }
    }

    /**
     * Registra una venta y mueve la existencia UNA vez, aunque el aviso llegue varias veces: descuenta al
     * quedar pagada y regresa las mismas piezas si se cancela.
     */
    public function procesarOrden(int $orderId, ?array $orden = null): ?MeliOrden
    {
        if ($orden === null) {
            $this->ensureToken();
            $r = $this->api()->get(self::BASE_URL . "/orders/{$orderId}");
            if ($r->status() === 404 || $r->status() === 403) {
                return null;
            }
            $orden = $r->throw()->json();
        }
        if ((int) ($orden['seller']['id'] ?? 0) !== (int) $this->config->seller_id) {
            return null;
        }
        $fecha = Carbon::parse($orden['date_created'])->utc();

        return Cache::lock("ml_orden_{$orderId}", 60)->block(30, fn () => DB::transaction(function () use ($orderId, $orden, $fecha) {
            $fila = MeliOrden::where('meli_order_id', $orderId)->lockForUpdate()->first() ?? new MeliOrden(['meli_order_id' => $orderId, 'empresa_id' => $this->config->empresa_id]);
            $previos = collect($fila->items ?? [])->values();
            $items = collect($orden['order_items'] ?? [])->values()->map(fn ($i, $n) => [
                'meli_item_id' => $i['item']['id'] ?? null, 'titulo' => $i['item']['title'] ?? '',
                'cantidad' => (int) ($i['quantity'] ?? 0), 'precio' => (float) ($i['unit_price'] ?? 0),
                'comision' => (float) ($i['sale_fee'] ?? 0), // por pieza
                'piezas' => $previos[$n]['piezas'] ?? [],
            ]);
            $fila->fill([
                'pack_id' => $orden['pack_id'] ?? null, 'status' => (string) $orden['status'], 'fecha' => $fecha,
                'total' => (float) ($orden['total_amount'] ?? $items->sum(fn ($i) => $i['precio'] * $i['cantidad'])),
                'comision' => round($items->sum(fn ($i) => $i['comision'] * $i['cantidad']), 2),
                'comprador' => $orden['buyer']['nickname'] ?? null,
            ]);

            if ($fila->status === 'paid' && ! $fila->descontada_at) {
                $items = $items->map(fn ($i) => ['piezas' => $this->descontar($i, $fecha, $orderId)] + $i);
                $fila->descontada_at = now();
                $sinLigar = $items->filter(fn ($i) => $i['piezas'] === [])->count();
                $fila->aviso = $sinLigar ? 'Tiene productos que no estaban ligados a tu inventario: no se descontaron.' : null;
            }
            if ($fila->status === 'cancelled' && $fila->descontada_at && ! $fila->regresada_at) {
                if (in_array('delivered', $orden['tags'] ?? [], true)) {
                    $fila->aviso = 'Se canceló después de entregarse. Si te regresaron la mercancía, súmala en Inventario.';
                } else {
                    $items->each(fn ($i) => $this->moverPiezas($i['piezas'], 1, $orderId, 'Venta cancelada en Mercado Libre'));
                    $fila->regresada_at = now();
                    $fila->aviso = null;
                }
            }
            $fila->items = $items->all();
            $fila->save();

            return $fila;
        }));
    }

    /** Descuenta un renglón y devuelve qué piezas salieron ([] = publicación sin ligar). */
    private function descontar(array $item, Carbon $fecha, int $orderId): array
    {
        $pm = ProductoMeli::with('kits')->where('meli_item_id', $item['meli_item_id'])->first();
        // Ligada después de la venta: la existencia que se capturó al ligar ya no incluía esa pieza.
        if (! $pm || $pm->created_at->gt($fecha)) {
            return [];
        }
        // El costo de hoy: si después sube, la ganancia de esta venta no cambia.
        $costo = fn ($id) => (float) Producto::whereKey($id)->value('precio_compra');
        $piezas = $pm->kits->isNotEmpty()
            ? $pm->kits->map(fn ($k) => ['producto_id' => $k->producto_id, 'cantidad' => $k->cantidad * $item['cantidad'], 'costo' => $costo($k->producto_id)])->all()
            : ($pm->producto_id ? [['producto_id' => $pm->producto_id, 'cantidad' => $item['cantidad'], 'costo' => $costo($pm->producto_id)]] : []);
        $this->moverPiezas($piezas, -1, $orderId, 'Vendido en Mercado Libre' . ($pm->kits->isNotEmpty() ? ' (kit)' : ''));

        return $piezas;
    }

    /** El cambio de existencia avisa solo a Mercado Libre (InventarioService::registrarCambio). */
    private function moverPiezas(array $piezas, int $signo, int $orderId, string $nota): void
    {
        foreach ($piezas as $p) {
            $producto = Producto::lockForUpdate()->find($p['producto_id']);
            if ($producto?->control_stock) {
                InventarioService::con(
                    ['tipo' => 'mercado_libre', 'referencia' => "ML {$orderId}", 'nota' => $nota],
                    fn () => $producto->increment('stock', $signo * $p['cantidad'])
                );
            }
        }
    }

    /** Busca ventas con cambios desde la última revisión, por si se perdió un aviso. Devuelve cuántas revisó. */
    public function revisarOrdenes(): int
    {
        $this->ensureToken();
        $empezo = now();
        // Una hora de traslape: repetir una orden no la descuenta dos veces.
        $desde = ($this->config->ordenes_revisadas_at ?? $this->config->conectado_at ?? now())->copy()->subHour();
        $total = 0;
        for ($offset = 0; $offset < 5000; $offset += 50) {
            $r = $this->api()->get(self::BASE_URL . '/orders/search', [
                'seller' => $this->config->seller_id, 'order.date_last_updated.from' => $desde->utc()->format('Y-m-d\TH:i:s.000\Z'),
                'sort' => 'date_asc', 'limit' => 50, 'offset' => $offset,
            ])->throw();
            $ordenes = $r->json('results') ?? [];
            foreach ($ordenes as $o) {
                $this->procesarOrden((int) $o['id'], $o);
                $total++;
            }
            if (count($ordenes) < 50) {
                break;
            }
        }
        $this->config->update(['ordenes_revisadas_at' => $empezo]);

        return $total;
    }

    // ==================== Categories ====================

    public function getSiteCategories(?string $siteId = null): array
    {
        $resolvedSiteId = $siteId ?: ($this->config->site_id ?? 'MLM');

        $request = Http::acceptJson();
        if ($this->config?->access_token) {
            $request = $request->withToken($this->getAccessToken());
        }

        $response = $request->get(self::BASE_URL . '/sites/' . $resolvedSiteId . '/categories');

        if ($response->ok() && is_array($response->json())) {
            return $response->json();
        }

        Log::warning('Mercado Libre categories request failed', [
            'site_id' => $resolvedSiteId,
            'status' => $response->status(),
            'body' => $response->body(),
        ]);

        return [];
    }

    public function getSiteCategoriesDebug(?string $siteId = null): array
    {
        $resolvedSiteId = $siteId ?: ($this->config->site_id ?? 'MLM');
        $request = Http::acceptJson();
        if ($this->config?->access_token) {
            $request = $request->withToken($this->getAccessToken());
        }

        $response = $request->get(self::BASE_URL . '/sites/' . $resolvedSiteId . '/categories');
        $json = $response->json();

        return [
            'site_id' => $resolvedSiteId,
            'ok' => $response->ok(),
            'status' => $response->status(),
            'is_array' => is_array($json),
            'count' => is_array($json) ? count($json) : null,
            'sample' => is_array($json) ? array_slice($json, 0, 3) : null,
            'body' => is_array($json) ? null : $response->body(),
        ];
    }

    public function getCategoryChildren(string $categoryId): array
    {
        $request = Http::acceptJson();
        if ($this->config?->access_token) {
            $request = $request->withToken($this->getAccessToken());
        }

        $response = $request->get(self::BASE_URL . '/categories/' . $categoryId . '/children');
        $children = $response->ok() && is_array($response->json()) ? $response->json() : [];

        if (!empty($children)) {
            return $children;
        }

        $categoryInfo = $this->getCategoryInfo($categoryId);
        return $categoryInfo['children_categories'] ?? [];
    }

    public function getCategoryInfo(string $categoryId): array
    {
        $request = Http::acceptJson();
        if ($this->config?->access_token) {
            $request = $request->withToken($this->getAccessToken());
        }

        $response = $request->get(self::BASE_URL . '/categories/' . $categoryId);

        return $response->ok() ? $response->json() : [];
    }

    public function getCategoryAttributes(string $categoryId): array
    {
        $request = Http::acceptJson();
        if ($this->config?->access_token) {
            $request = $request->withToken($this->getAccessToken());
        }

        $response = $request->get(self::BASE_URL . '/categories/' . $categoryId . '/attributes');

        return $response->ok() && is_array($response->json()) ? $response->json() : [];
    }

    public function searchCategories(string $query, ?string $siteId = null): array
    {
        $resolvedSiteId = $siteId ?: ($this->config->site_id ?? 'MLM');

        $request = Http::acceptJson();
        if ($this->config?->access_token) {
            $request = $request->withToken($this->getAccessToken());
        }

        $response = $request->get(self::BASE_URL . '/sites/' . $resolvedSiteId . '/domain_discovery/search', [
                'q' => $query,
                'limit' => 8,
            ]);

        return $response->ok() ? $response->json() : [];
    }

    public function getCategoryPredictors(string $title, string $description = ''): array
    {
        $resolvedSiteId = $this->config->site_id ?? 'MLM';

        $request = Http::acceptJson();
        if ($this->config?->access_token) {
            $request = $request->withToken($this->getAccessToken());
        }

        $response = $request->get(self::BASE_URL . '/sites/' . $resolvedSiteId . '/domain_discovery/search', [
                'q' => $title,
                'limit' => 5,
            ]);

        return $response->ok() ? $response->json() : [];
    }

    // ==================== Helpers ====================

    protected function getAccessToken(): string
    {
        if ($this->config?->isTokenExpiringSoon()) {
            $this->refreshToken();
        }
        if (! $this->isConnected()) {
            throw new \Exception('Mercado Libre no está conectado');
        }

        return $this->config->access_token;
    }

    protected function ensureToken(): void
    {
        $this->getAccessToken();
    }

    protected function uploadItemPicture(string $path): array
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            throw new \RuntimeException('Las imágenes por URL ya no se envían a Mercado Libre. Carga la foto como archivo del producto.');
        }

        if (!Storage::disk('public')->exists($path)) {
            throw new \RuntimeException('No se encontró la imagen "' . basename($path) . '" en el storage del producto.');
        }

        $fullPath = Storage::disk('public')->path($path);
        $response = Http::withToken($this->getAccessToken())
            ->acceptJson()
            ->attach('file', file_get_contents($fullPath), basename($fullPath))
            ->post(self::BASE_URL . '/pictures/items/upload');

        if ($response->successful() && !empty($response->json('id'))) {
            return ['id' => $response->json('id')];
        }

        Log::warning('Mercado Libre picture upload failed', [
            'path' => $path,
            'status' => $response->status(),
            'body' => $response->body(),
        ]);

        $message = $response->json('message') ?: $response->json('error') ?: 'La imagen no cumple con las reglas de Mercado Libre.';
        throw new \RuntimeException('Mercado Libre rechazó la imagen "' . basename($path) . '": ' . $message);
    }

    protected function buildPicturesFromProduct(Producto $producto): array
    {
        $imagePaths = [];
        if (!empty($producto->imagenes) && is_array($producto->imagenes)) {
            $imagePaths = array_merge($imagePaths, $producto->imagenes);
        }
        if ($producto->imagen) {
            $imagePaths[] = $producto->imagen;
        }

        $pictures = [];
        foreach (array_values(array_unique(array_filter($imagePaths))) as $imagePath) {
            if (filter_var($imagePath, FILTER_VALIDATE_URL)) {
                throw new \RuntimeException('Las imágenes por URL ya no se envían a Mercado Libre. Carga la foto como archivo del producto.');
            }

            $pictures[] = $this->uploadItemPicture($imagePath);
        }

        return $pictures;
    }

    protected function guessCategory(Producto $producto): string
    {
        // Default categories by site (Mexico MLM)
        if ($producto->categoria) {
            $catName = strtolower($producto->categoria->nombre);
            $categories = $this->getDefaultCategories();

            foreach ($categories as $keyword => $catId) {
                if (str_contains($catName, $keyword)) {
                    return $catId;
                }
            }
        }

        return $this->getDefaultCategories()['default'];
    }

    protected function getDefaultCategories(): array
    {
        return [
            'alimento' => 'MLM1430',
            'bebida' => 'MLM1431',
            'electronica' => 'MLM1648',
            'ropa' => 'MLM1442',
            'hogar' => 'MLM1923',
            'juguete' => 'MLM1268',
            'default' => 'MLM1923', // General
        ];
    }

    // ==================== Import from ML ====================

    /** Por qué una publicación no se puede ligar a un producto, o null. */
    private static function noLigable(array $body): ?string
    {
        return match (true) {
            ! empty($body['variations']) => 'Tiene variantes (talla, color): todavía no se puede ligar.',
            ($body['shipping']['logistic_type'] ?? null) === 'fulfillment' => 'Está en Full: su existencia la maneja Mercado Libre.',
            default => null,
        };
    }

    private static function candidatos(): \Illuminate\Support\Collection
    {
        return Producto::where('es_kit', false)->get(['id', 'nombre', 'precio', 'stock', 'codigo', 'codigo_barras']);
    }

    /**
     * Producto que corresponde a una publicación. `seguro` = mismo código o mismo nombre. Uno solo parecido
     * ("Labial rojo 01" y "Labial rojo 02") lo confirma el usuario: ligar mal manda la existencia de otro.
     *
     * @return array{producto: Producto, seguro: bool, similitud: int}|null
     */
    private static function emparejar(array $body, \Illuminate\Support\Collection $candidatos): ?array
    {
        $codigos = collect($body['attributes'] ?? [])->whereIn('id', ['GTIN', 'SELLER_SKU'])->pluck('value_name')
            ->push($body['seller_custom_field'] ?? null)->map(fn ($c) => ltrim(trim((string) $c), '0'))->filter();
        $titulo = mb_strtolower(trim($body['title']));
        $mejor = null;
        $pctMejor = 78;
        foreach ($candidatos as $p) {
            foreach ([$p->codigo_barras, $p->codigo] as $codigo) {
                if (filled($codigo) && $codigos->contains(ltrim(trim($codigo), '0'))) {
                    return ['producto' => $p, 'seguro' => true, 'similitud' => 100];
                }
            }
            similar_text($titulo, mb_strtolower(trim($p->nombre)), $pct);
            if ($pct >= $pctMejor) {
                [$mejor, $pctMejor] = [$p, $pct];
            }
        }
        // Dos productos con el mismo nombre: tampoco es seguro cuál es.
        $iguales = $mejor ? $candidatos->filter(fn ($p) => mb_strtolower(trim($p->nombre)) === $titulo)->count() : 0;

        return $mejor ? ['producto' => $mejor, 'seguro' => $iguales === 1, 'similitud' => (int) round($pctMejor)] : null;
    }

    public function getMisPublicaciones(int $offset = 0, int $limit = 50): array
    {
        $this->ensureToken();

        $sellerId = $this->config->seller_id;

        if (!$sellerId) {
            throw new \Exception('No hay seller_id configurado');
        }

        $searchResp = Http::withToken($this->getAccessToken())
            ->get(self::BASE_URL . "/users/{$sellerId}/items/search", [
                'limit' => $limit,
                'offset' => $offset,
            ]);

        if ($searchResp->failed()) {
            throw new \Exception('Error al obtener publicaciones: ' . $searchResp->body());
        }

        $searchData = $searchResp->json();
        $itemIds = $searchData['results'] ?? [];
        $paging = $searchData['paging'] ?? ['total' => 0, 'limit' => $limit, 'offset' => $offset];

        if (empty($itemIds)) {
            return ['items' => [], 'paging' => $paging];
        }

        $candidatos = self::candidatos();
        $chunks = array_chunk($itemIds, 20);
        $items = [];

        foreach ($chunks as $chunk) {
            $detailResp = Http::withToken($this->getAccessToken())
                ->get(self::BASE_URL . '/items', ['ids' => implode(',', $chunk)]);

            if ($detailResp->ok()) {
                foreach ($detailResp->json() as $entry) {
                    if (($entry['code'] ?? 200) === 200 && isset($entry['body'])) {
                        $body = $entry['body'];
                        $items[] = [
                            'meli_item_id' => $body['id'],
                            'title' => $body['title'],
                            'price' => $body['price'],
                            'currency_id' => $body['currency_id'],
                            'available_quantity' => $body['available_quantity'] ?? 0,
                            'status' => $body['status'],
                            'thumbnail' => $body['thumbnail'] ?? null,
                            'category_id' => $body['category_id'] ?? null,
                            'condition' => $body['condition'] ?? 'new',
                            'listing_type_id' => $body['listing_type_id'] ?? null,
                            'permalink' => $body['permalink'] ?? null,
                            'no_ligable' => self::noLigable($body),
                            'match' => self::emparejar($body, $candidatos),
                        ];
                    }
                }
            }
        }

        $yaLigados = \App\Models\ProductoMeli::whereIn('meli_item_id', array_column($items, 'meli_item_id'))
            ->with('producto:id,nombre,precio,stock')
            ->get()
            ->keyBy('meli_item_id');

        foreach ($items as &$item) {
            $ligado = $yaLigados[$item['meli_item_id']] ?? null;
            $item['ya_importado'] = (bool) $ligado;
            $item['producto_id'] = $ligado?->producto_id;
            $item['producto_existente'] = $ligado?->producto ? [
                'id' => $ligado->producto->id,
                'nombre' => $ligado->producto->nombre,
            ] : null;

            $match = $ligado ? null : $item['match'];
            unset($item['match']);
            $item['match_producto'] = $match ? $match['producto']->only(['id', 'nombre', 'precio', 'stock'])
                + ['similitud' => $match['similitud'], 'seguro' => $match['seguro']] : null;
            $item['accion'] = $ligado ? 'ya_ligado' : ($match ? 'ligar' : 'crear');
        }

        return ['items' => $items, 'paging' => $paging];
    }

    /**
     * Marca del atributo BRAND de una publicación de ML: la busca por nombre en el
     * catálogo de marcas del negocio o la crea. Null si la publicación no trae marca.
     */
    private function marcaDesdeAtributos(array $attributes): ?int
    {
        foreach ($attributes as $attr) {
            if (($attr['id'] ?? null) !== 'BRAND') continue;
            $nombre = trim((string) ($attr['value_name'] ?? ''));
            if ($nombre === '') return null;

            $marca = \App\Models\Marca::whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])->first()
                ?? \App\Models\Marca::create(['nombre' => $nombre, 'color' => '#6366f1', 'activo' => true]);

            return $marca->id;
        }

        return null;
    }

    /**
     * @param  array<string, int|null>  $ligas  Lo que eligió el usuario por publicación: id del producto, o null = crear uno nuevo.
     */
    public function importarProductos(array $meliItemIds, array $ligas = []): array
    {
        $this->ensureToken();

        $importados = [];
        $errores = [];
        $candidatos = self::candidatos();

        foreach (array_chunk($meliItemIds, 20) as $chunk) {
            $detailResp = Http::withToken($this->getAccessToken())
                ->get(self::BASE_URL . '/items', ['ids' => implode(',', $chunk)]);

            if ($detailResp->failed()) {
                $errores[] = ['id' => null, 'error' => 'Mercado Libre no respondió por ' . count($chunk) . ' publicaciones. Intenta de nuevo.'];
                continue;
            }

            foreach ($detailResp->json() as $entry) {
                if (($entry['code'] ?? 200) !== 200 || !isset($entry['body'])) continue;

                $body = $entry['body'];
                $meliId = $body['id'];

                if (\App\Models\ProductoMeli::where('meli_item_id', $meliId)->exists()) {
                    $errores[] = ['id' => $meliId, 'error' => 'Ya ligado a un producto'];
                    continue;
                }

                if ($motivo = self::noLigable($body)) {
                    $errores[] = ['id' => $meliId, 'error' => ($body['title'] ?? $meliId) . ': ' . $motivo];
                    continue;
                }

                try {
                    if (array_key_exists($meliId, $ligas)) {
                        $producto = $ligas[$meliId] ? Producto::where('es_kit', false)->findOrFail($ligas[$meliId]) : null;
                    } else {
                        $match = self::emparejar($body, $candidatos);
                        if ($match && ! $match['seguro']) {
                            $errores[] = ['id' => $meliId, 'error' => "{$body['title']}: se parece a \"{$match['producto']->nombre}\". Elige si es el mismo."];
                            continue;
                        }
                        $producto = $match ? $match['producto']->fresh() : null;
                    }

                    $accion = 'ligado';

                    if (!$producto) {
                        // No existe — crear nuevo
                        $producto = Producto::create([
                            'nombre' => $body['title'],
                            'precio' => $body['price'],
                            'precio_compra' => 0,
                            'stock' => $body['available_quantity'] ?? 0,
                            'stock_minimo' => 0,
                            'activo' => $body['status'] === 'active',
                            'disponible_ml' => true,
                            'control_stock' => true,
                            'unidad' => 'pza',
                            'imagen' => $body['thumbnail'] ?? null,
                            'marca_id' => $this->marcaDesdeAtributos($body['attributes'] ?? []),
                        ]);
                        $accion = 'creado';
                        $candidatos->push($producto);
                    } else {
                        // Existe — solo actualizar disponible_ml
                        $producto->update(['disponible_ml' => true]);
                    }

                    \App\Models\ProductoMeli::create([
                        'producto_id' => $producto->id,
                        'meli_item_id' => $meliId,
                        'status' => $body['status'],
                        'listing_type_id' => $body['listing_type_id'] ?? null,
                        'price_usd' => $body['price'],
                        'published_at' => now(),
                        'last_sync_at' => now(),
                    ]);

                    // Desde aquí manda la existencia de EventPOS.
                    if ($this->config->auto_sync_stock) {
                        SubirExistenciaMercadoLibre::dispatch($this->config->empresa_id, $producto->id);
                    }

                    $importados[] = ['id' => $meliId, 'producto_id' => $producto->id, 'nombre' => $producto->nombre, 'accion' => $accion];
                } catch (\Throwable $e) {
                    $errores[] = ['id' => $meliId, 'error' => $e->getMessage()];
                }
            }
        }

        return ['importados' => $importados, 'errores' => $errores];
    }

    // ==================== Kits ====================

    public function setKitComponentes(ProductoMeli $pm, array $componentes): void
    {
        $pm->kits()->delete();

        foreach ($componentes as $comp) {
            if (empty($comp['producto_id']) || empty($comp['cantidad'])) continue;
            ProductoMeliKit::create([
                'producto_meli_id' => $pm->id,
                'producto_id' => $comp['producto_id'],
                'cantidad' => max(1, (int) $comp['cantidad']),
            ]);
        }

        $pm->load('kits');
        $this->subirExistencia($pm);
    }
}
