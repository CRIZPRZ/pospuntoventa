<?php

namespace Tests;

use App\Services\RevisionCuentasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Al terminar cada prueba, deudas, pagos, cajas y existencias deben cuadrar. Poner en false solo si la prueba
     * escribe esos datos a mano (p. ej. un turno con total_efectivo ya puesto), nunca para callar un error.
     */
    protected bool $cuentasCuadran = true;

    protected function tearDown(): void
    {
        try {
            // Sin RefreshDatabase la prueba no escribe en la base, y su esquema puede ser de antes de la última migración.
            if ($this->cuentasCuadran && $this->app && in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
                $this->assertSame([], app(RevisionCuentasService::class)->revisar()->all(), 'La prueba dejó cuentas que no cuadran.');
            }
        } finally {
            parent::tearDown();
        }
    }
}
