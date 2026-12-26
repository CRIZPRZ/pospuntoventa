<?php

namespace App\Services;

use App\Models\CampoProducto;
use App\Models\Categoria;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\ProductoCambio;
use App\Models\Proveedor;

/**
 * Historial de cambios de un producto. Lo llama el observer de Producto, así queda registrado
 * venga de donde venga el cambio (formulario, Excel, ticket, Mercado Libre…). La existencia no
 * se anota aquí: es el kardex (InventarioService).
 */
class HistorialProductoService
{
    /** columna => [etiqueta, tipo]. Una columna nueva de producto debe agregarse aquí. */
    private const CAMPOS = [
        'nombre'            => ['Nombre', 'texto'],
        'descripcion'       => ['Descripción', 'texto'],
        'codigo'            => ['Código', 'texto'],
        'codigo_barras'     => ['Código de barras', 'texto'],
        'precio'            => ['Precio de venta', 'dinero'],
        'precio_mayoreo'    => ['Precio mayoreo', 'dinero'],
        'mayoreo_desde'     => ['Mayoreo desde', 'minimo'],
        'precio_compra'     => ['Precio de compra', 'dinero'],
        'stock_minimo'      => ['Stock mínimo', 'minimo'],
        'unidad'            => ['Se vende por', 'texto'],
        'categoria_id'      => ['Categoría', Categoria::class],
        'marca_id'          => ['Marca', Marca::class],
        'proveedor_id'      => ['Proveedor principal', Proveedor::class],
        'activo'            => ['Activo', 'si_no'],
        'disponible_ml'     => ['Disponible en Mercado Libre', 'si_no'],
        'control_stock'     => ['Controla existencias', 'si_no'],
        'puntos_por_unidad' => ['Puntos por unidad', 'texto'],
    ];

    /** Llamar en el evento `updated`, cuando el modelo todavía conserva los valores originales. */
    public static function registrarEdicion(Producto $producto): void
    {
        $cambios = [];
        foreach (self::CAMPOS as $columna => [$etiqueta, $tipo]) {
            if (! $producto->wasChanged($columna)) {
                continue;
            }
            $antes   = self::texto($producto->getRawOriginal($columna), $tipo);
            $despues = self::texto($producto->getAttributes()[$columna] ?? null, $tipo);
            // "45" y "45.00", o vacío y 0, son el mismo valor.
            if ($antes !== $despues) {
                $cambios[] = ['campo' => $etiqueta, 'antes' => $antes, 'despues' => $despues];
            }
        }
        if ($producto->wasChanged('atributos')) {
            array_push($cambios, ...self::camposPropios($producto));
        }
        if ($producto->wasChanged(['imagenes', 'imagen'])) {
            $fotos     = fn ($imagenes, $imagen) => json_decode($imagenes ?? '[]', true) ?: array_filter([$imagen]);
            $antes     = $fotos($producto->getRawOriginal('imagenes'), $producto->getRawOriginal('imagen'));
            $despues   = $fotos($producto->getAttributes()['imagenes'] ?? null, $producto->getAttributes()['imagen'] ?? null);
            if ($antes !== $despues) {
                $cambios[] = ['campo' => 'Fotos', 'antes' => (string) count($antes), 'despues' => count($despues) . (count($antes) === count($despues) ? ' (cambiaron)' : '')];
            }
        }

        self::registrar($producto, $cambios);
    }

    /** @param array<int, array{campo: string, antes: ?string, despues: ?string}> $cambios */
    public static function registrar(Producto $producto, array $cambios): void
    {
        if (! $cambios || ! $producto->empresa_id) {
            return;
        }
        $ctx = InventarioService::contextoActual();

        ProductoCambio::create([
            'empresa_id'    => $producto->empresa_id,
            'producto_id'   => $producto->id,
            'movimiento_id' => InventarioService::movimientoDelGuardado($producto),
            'user_id'       => $ctx['user_id'] ?? auth()->id(),
            'origen'        => $ctx['referencia'] ?? null,
            'cambios'       => $cambios,
        ]);
    }

    /** Campos personalizados del negocio (Talla, Color…), uno por renglón. */
    private static function camposPropios(Producto $producto): array
    {
        $antes   = json_decode($producto->getRawOriginal('atributos') ?? '[]', true) ?: [];
        $despues = $producto->atributos ?? [];
        $ids     = array_filter(
            array_unique([...array_keys($antes), ...array_keys($despues)]),
            fn ($id) => (string) ($antes[$id] ?? '') !== (string) ($despues[$id] ?? '')
        );
        $nombres = $ids ? CampoProducto::query()->whereIn('id', $ids)->pluck('nombre', 'id') : [];

        return array_values(array_map(fn ($id) => [
            'campo'   => $nombres[$id] ?? 'Campo eliminado',
            'antes'   => self::texto($antes[$id] ?? null, 'texto'),
            'despues' => self::texto($despues[$id] ?? null, 'texto'),
        ], $ids));
    }

    private static function texto(mixed $valor, string $tipo): ?string
    {
        if ($tipo === 'si_no') {
            return $valor ? 'Sí' : 'No';
        }
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        return match ($tipo) {
            'texto'  => (string) $valor,
            'dinero' => (float) $valor == 0 ? null : '$' . number_format((float) $valor, 2),
            'minimo' => (float) $valor == 0 ? null : (string) \App\Support\Cantidad::num($valor),
            default  => $tipo::withoutGlobalScopes()->whereKey($valor)->value('nombre') ?? "#{$valor}",
        };
    }
}
