<?php

namespace App\Services\TicketIa;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Lector de tickets con Google Gemini (API generateContent, salida JSON con esquema).
 * La key va en el header x-goog-api-key, nunca en la URL (no queda en logs).
 */
class GeminiLectorTicket implements LectorTicket
{
    private const PROMPT = <<<'TXT'
Eres un capturista de inventario en México. Las imágenes son fotos de UN ticket o nota de compra de mercancía a un proveedor (si hay varias, son partes del mismo ticket, en orden).

Extrae cada producto comprado como un renglón:
- codigo: el código del producto tal como está impreso (código de barras o clave del proveedor). Cópialo exacto, sin espacios. null si el renglón no trae código.
- descripcion: la descripción del producto tal como está impresa.
- marca: la marca del producto si se distingue en la descripción (p. ej. "pink up", "bissu", "italia"), escrita como nombre propio ("Pink Up"). null si no se distingue.
- cantidad: número de piezas, o el peso o medida con sus decimales si se vende por kilo, litro o metro.
- precio_unitario: precio por pieza (o por kilo, litro o metro) tal como está impreso.
- importe: importe del renglón (cantidad × precio) tal como está impreso.

Reglas:
- Es común que un producto ocupe dos líneas (descripción arriba; código, cantidad "X" precio e importe abajo). Júntalas en un solo renglón.
- No incluyas subtotales, IVA, descuentos globales, total, forma de pago, cambio ni datos del negocio como renglones.
- Ignora rayas, firmas o marcas hechas a mano encima del texto; lee el texto impreso debajo.
- No inventes. Si un número no se lee, déjalo en null.
- proveedor: nombre del negocio que emite el ticket, si aparece.
- total: total del ticket. total_articulos: número de artículos que indica el ticket, si lo indica.
TXT;

    public function leer(array $fotos): array
    {
        $key = config('services.gemini.key');
        if (!$key) {
            throw new TicketIaException('La lectura de tickets no está configurada. Contacta a soporte.');
        }

        $parts = [];
        foreach ($fotos as $foto) {
            /** @var UploadedFile $foto */
            $parts[] = ['inline_data' => [
                'mime_type' => $this->mime($foto),
                'data'      => base64_encode((string) file_get_contents($foto->getRealPath())),
            ]];
        }
        $parts[] = ['text' => self::PROMPT];

        $modelo = config('services.gemini.model');
        $url = rtrim(config('services.gemini.url'), '/') . "/models/{$modelo}:generateContent";

        $thinking = config('services.gemini.thinking');
        try {
            $res = $this->enviar($url, $key, $parts, $thinking);
            // Cada modelo acepta niveles de "pensamiento" distintos (p. ej. Flash no acepta "minimal").
            // Si el modelo rechaza el nivel configurado, se reintenta con su default.
            if ($thinking && $res->status() === 400 && str_contains(strtolower((string) $res->body()), 'thinking')) {
                Log::warning('ticket_ia.gemini_thinking_no_soportado', ['model' => $modelo, 'thinking' => $thinking]);
                $res = $this->enviar($url, $key, $parts, null);
            }
        } catch (ConnectionException $e) {
            Log::warning('ticket_ia.gemini_conexion', ['message' => $e->getMessage()]);
            throw new TicketIaException('No se pudo conectar con el servicio de lectura o tardó demasiado. Intenta de nuevo.');
        }

        if ($res->status() === 503) {
            throw new TicketIaException('El servicio de lectura está saturado en este momento. Intenta de nuevo en un minuto.');
        }
        if ($res->status() === 429) {
            throw new TicketIaException('Se alcanzó el límite de lecturas por ahora. Espera un minuto e intenta de nuevo.');
        }
        if (in_array($res->status(), [401, 403], true) || ($res->status() === 400 && str_contains((string) $res->body(), 'API_KEY'))) {
            Log::error('ticket_ia.gemini_key', ['status' => $res->status(), 'body' => mb_substr((string) $res->body(), 0, 500)]);
            throw new TicketIaException('La lectura de tickets no está configurada correctamente. Contacta a soporte.');
        }
        if ($res->failed()) {
            Log::error('ticket_ia.gemini_error', ['status' => $res->status(), 'body' => mb_substr((string) $res->body(), 0, 1000)]);
            throw new TicketIaException('No se pudo leer el ticket. Intenta de nuevo o con otra foto.');
        }

        $texto = collect($res->json('candidates.0.content.parts', []))->pluck('text')->filter()->implode('');
        $datos = json_decode($texto, true);
        if (!is_array($datos) || !isset($datos['lineas']) || !is_array($datos['lineas'])) {
            Log::warning('ticket_ia.gemini_sin_json', ['finish' => $res->json('candidates.0.finishReason'), 'texto' => mb_substr($texto, 0, 500)]);
            throw new TicketIaException('No se pudo leer el ticket. Toma la foto de frente, con buena luz y que se vea completo.');
        }

        return $this->limpiar($datos);
    }

    private function enviar(string $url, string $key, array $parts, ?string $thinking): \Illuminate\Http\Client\Response
    {
        return Http::withHeaders(['x-goog-api-key' => $key])
            ->timeout((int) config('services.gemini.timeout', 50))
            ->post($url, [
                'contents' => [['role' => 'user', 'parts' => $parts]],
                'generationConfig' => array_filter([
                    'temperature'      => 0,
                    'responseMimeType' => 'application/json',
                    'responseSchema'   => $this->esquema(),
                    // Gemini 3.x "piensa" antes de responder; para transcribir un ticket no hace falta:
                    // con Flash + low un ticket de 33 renglones tardó 48 s, con Flash-Lite + minimal 6 s (mismo resultado).
                    'thinkingConfig'   => $thinking ? ['thinkingLevel' => $thinking] : null,
                ], fn ($v) => $v !== null),
            ]);
    }

    private function mime(UploadedFile $foto): string
    {
        $mime = $foto->getMimeType() ?: 'image/jpeg';
        return in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'], true) ? $mime : 'image/jpeg';
    }

    private function esquema(): array
    {
        $num = ['type' => 'NUMBER', 'nullable' => true];
        return [
            'type' => 'OBJECT',
            'properties' => [
                'proveedor'       => ['type' => 'STRING', 'nullable' => true],
                'total'           => $num,
                'total_articulos' => $num,
                'lineas' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'codigo'          => ['type' => 'STRING', 'nullable' => true],
                            'descripcion'     => ['type' => 'STRING'],
                            'marca'           => ['type' => 'STRING', 'nullable' => true],
                            'cantidad'        => $num,
                            'precio_unitario' => $num,
                            'importe'         => $num,
                        ],
                        'required' => ['descripcion'],
                    ],
                ],
            ],
            'required' => ['lineas'],
        ];
    }

    private function limpiar(array $d): array
    {
        $num = fn ($v) => is_numeric($v) ? (float) $v : null;
        $lineas = [];
        foreach ($d['lineas'] as $l) {
            if (!is_array($l)) {
                continue;
            }
            $desc = trim((string) ($l['descripcion'] ?? ''));
            $codigo = isset($l['codigo']) ? preg_replace('/\s+/', '', (string) $l['codigo']) : null;
            if ($desc === '' && !$codigo) {
                continue;
            }
            $lineas[] = [
                'codigo'          => $codigo !== '' ? $codigo : null,
                'descripcion'     => mb_substr($desc, 0, 255),
                'marca'           => isset($l['marca']) && trim((string) $l['marca']) !== '' ? mb_substr(trim((string) $l['marca']), 0, 100) : null,
                'cantidad'        => $num($l['cantidad'] ?? null),
                'precio_unitario' => $num($l['precio_unitario'] ?? null),
                'importe'         => $num($l['importe'] ?? null),
            ];
        }

        return [
            'proveedor'       => isset($d['proveedor']) ? mb_substr(trim((string) $d['proveedor']), 0, 255) ?: null : null,
            'total'           => $num($d['total'] ?? null),
            'total_articulos' => $num($d['total_articulos'] ?? null),
            'lineas'          => array_slice($lineas, 0, 500),
        ];
    }
}
