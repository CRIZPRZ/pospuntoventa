<?php

namespace App\Support;

use App\Models\Producto;

/**
 * Cantidades de producto. Lo que se vende por pieza va en enteros; lo que se vende a granel
 * (`productos.unidad` = kg, litro o metro) acepta fracciones.
 *
 * Existencias: 3 decimales (gramos). Partidas de venta: 5, para que "$50 de jamón" cobre $50.00 exactos.
 * No usar `(int)` con cantidades ni existencias: usar `num()`.
 */
class Cantidad
{
    /** unidad => [abreviatura, clave SAT, nombre en la factura] */
    public const GRANEL = [
        'kg'    => ['kg', 'KGM', 'Kilogramo'],
        'litro' => ['L', 'LTR', 'Litro'],
        'metro' => ['m', 'MTR', 'Metro'],
    ];

    private const ALIAS = [
        'kg'    => ['kg', 'kgs', 'kilo', 'kilos', 'kilogramo', 'kilogramos', 'granel', 'peso'],
        'litro' => ['l', 'lt', 'lts', 'litro', 'litros'],
        'metro' => ['m', 'mt', 'mts', 'metro', 'metros'],
        'pieza' => ['pieza', 'piezas', 'pza', 'pzas', 'pz', 'pzs', 'unidad', 'unidades', 'und', 'u', 'h87'],
    ];

    /** Entero si no tiene fracción (5, no 5.0), para que las piezas sigan siendo enteras en todos lados. */
    public static function num(mixed $n, int $decimales = 3): int|float
    {
        $n = round((float) $n, $decimales);

        return floor($n) === $n ? (int) $n : $n;
    }

    public static function esGranel(?string $unidad): bool
    {
        return isset(self::GRANEL[$unidad ?? '']);
    }

    /** "1.25 kg"; por pieza, solo el número. */
    public static function texto(mixed $n, ?string $unidad = null): string
    {
        return self::num($n) . (self::esGranel($unidad) ? ' ' . self::GRANEL[$unidad][0] : '');
    }

    /** "Kilos", "KG", "pza"… → kg | litro | metro | pieza; null si no se reconoce. */
    public static function unidad(?string $texto): ?string
    {
        $t = trim(mb_strtolower((string) $texto), " .\t\n");
        foreach (self::ALIAS as $unidad => $alias) {
            if (in_array($t, $alias, true)) {
                return $unidad;
            }
        }

        return null;
    }

    /** La cantidad lista para usar. Rechaza fracciones de lo que se vende por pieza. */
    public static function exigir(Producto $producto, mixed $n, int $decimales = 3): int|float
    {
        $n = self::num($n, $decimales);
        abort_if(is_float($n) && ! self::esGranel($producto->unidad), 422, "{$producto->nombre} se vende por pieza: la cantidad debe ser un número entero.");

        return $n;
    }
}
