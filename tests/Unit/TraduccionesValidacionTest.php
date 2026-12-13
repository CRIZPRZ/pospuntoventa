<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Sin lang/es los errores salían como la clave cruda ("validation.exists"). */
class TraduccionesValidacionTest extends TestCase
{
    public function test_los_mensajes_de_validacion_estan_en_espanol(): void
    {
        $this->assertSame('es', app()->getLocale());

        $errores = Validator::make(
            ['precio' => 'abc', 'proveedor_id' => ''],
            ['precio' => 'numeric', 'nombre' => 'required']
        )->errors()->all();

        $this->assertContains('El campo precio debe ser un número.', $errores);
        $this->assertContains('El campo nombre es obligatorio.', $errores);
        foreach ($errores as $mensaje) {
            $this->assertStringNotContainsString('validation.', $mensaje);
        }
    }
}
