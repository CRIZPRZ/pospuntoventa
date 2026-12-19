<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ProductoController;
use App\Models\Empresa;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Stock bajo / sin stock se filtran en el servidor, sobre todo el catálogo y no solo la página visible. */
class ProductosFiltroEstadoTest extends TestCase
{
    use RefreshDatabase;

    private function listar(array $params): array
    {
        $request = Request::create('/x', 'GET', $params);
        app()->instance('request', $request); // el paginador lee `page` de aquí

        return app(ProductoController::class)->index($request)->getData(true);
    }

    public function test_filtros_de_stock_y_paginas_sin_repetidos(): void
    {
        $empresa = Empresa::query()->create(['nombre' => 'T', 'slug' => 't-filtro', 'email' => 'filtro@example.test']);
        app()->instance('tenant_id', $empresa->id);

        // El agotado es el más viejo: queda en la última página.
        $this->travelTo(now()->subDay());
        Producto::create(['nombre' => 'Agotado', 'precio' => 1, 'stock' => 0]);
        Producto::create(['nombre' => 'Bajo', 'precio' => 1, 'stock' => 2, 'stock_minimo' => 5]);
        $this->travelBack();
        $this->freezeTime();
        foreach (range(1, 12) as $i) {
            Producto::create(['nombre' => "P$i", 'precio' => 1, 'stock' => 1]); // mínimo general 1: cumple
        }

        $sin = $this->listar(['stock' => 'sin_stock', 'per_page' => 5]);
        $this->assertSame(1, $sin['total']);
        $this->assertSame('Agotado', $sin['data'][0]['nombre']);

        $bajo = $this->listar(['stock' => 'bajo', 'per_page' => 5]);
        $this->assertSame(['Bajo'], array_column($bajo['data'], 'nombre'));

        $this->assertSame(14, $this->listar(['mercado_libre' => 'not_published'])['total']);
        $this->assertSame(0, $this->listar(['mercado_libre' => 'published'])['total']);

        $ids = collect([1, 2, 3])->flatMap(fn ($p) => array_column($this->listar(['per_page' => 5, 'page' => $p])['data'], 'id'));
        $this->assertCount(14, $ids->unique());
    }
}
