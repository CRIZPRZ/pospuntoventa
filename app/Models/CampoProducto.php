<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Campo personalizado de producto (ej. Talla, Color). Catálogo por empresa.
 * El valor de cada producto se guarda en productos.atributos[{id}].
 */
class CampoProducto extends Model
{
    protected $table = 'campos_producto';

    public const TIPOS = ['texto', 'numero', 'lista'];

    protected $fillable = ['empresa_id', 'nombre', 'tipo', 'opciones', 'mostrar_en_tabla', 'orden'];

    protected $casts = [
        'opciones'         => 'array',
        'mostrar_en_tabla' => 'boolean',
        'orden'            => 'integer',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (app()->bound('tenant_id')) {
                $builder->where('empresa_id', app('tenant_id'));
            }
        });

        static::creating(function (self $model) {
            if (!$model->empresa_id && app()->bound('tenant_id')) {
                $model->empresa_id = app('tenant_id');
            }
        });
    }

    /**
     * Normaliza el valor que llega para este campo. Null = sin valor (se quita del producto).
     * En campos lista, un valor nuevo se agrega a las opciones (así funciona la importación).
     */
    public function normalizar(mixed $valor): string|float|null
    {
        if ($valor === null || (is_string($valor) && trim($valor) === '')) {
            return null;
        }

        if ($this->tipo === 'numero') {
            $n = str_replace([',', '$', ' '], '', (string) $valor);
            return is_numeric($n) ? round((float) $n, 4) : null;
        }

        $texto = mb_substr(trim((string) $valor), 0, 255);

        if ($this->tipo === 'lista') {
            $opciones = $this->opciones ?? [];
            $existente = collect($opciones)->first(fn ($o) => mb_strtolower($o) === mb_strtolower($texto));
            if ($existente !== null) {
                return $existente;
            }
            $this->opciones = [...$opciones, $texto];
            $this->save();
        }

        return $texto;
    }
}
