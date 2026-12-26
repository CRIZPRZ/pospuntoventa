<?php

namespace App\Casts;

use App\Support\Cantidad;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/** Columna decimal que se lee como 5 (no "5.000") o 1.25. `CantidadCast::class.':5'` cambia los decimales. */
class CantidadCast implements CastsAttributes, ComparesCastableAttributes
{
    public function __construct(private int $decimales = 3) {}

    public function get(Model $model, string $key, mixed $value, array $attributes): int|float|null
    {
        return $value === null ? null : Cantidad::num($value, $this->decimales);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): int|float|null
    {
        return $value === null || $value === '' ? null : Cantidad::num($value, $this->decimales);
    }

    /** MySQL regresa "5.000": sin esto, guardar 5 contaría como cambio. */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        return ($firstValue === null) === ($secondValue === null)
            && Cantidad::num($firstValue, $this->decimales) === Cantidad::num($secondValue, $this->decimales);
    }
}
