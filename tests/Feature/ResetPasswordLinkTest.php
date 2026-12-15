<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Tests\TestCase;

/**
 * El link del correo de restablecer contraseña debe apuntar al frontend
 * configurado (config('app.frontend_url')), no a localhost. Antes se leía con
 * env() dentro de la notificación, que devuelve null con la config cacheada
 * en producción y caía a http://localhost:5173.
 */
class ResetPasswordLinkTest extends TestCase
{
    public function test_link_usa_frontend_url_configurado(): void
    {
        config(['app.frontend_url' => 'https://eventpos.online']);

        $user = new User(['email' => 'cliente@ejemplo.com']);
        $mail = (new ResetPasswordNotification('tok123'))->toMail($user);

        $url = $mail->viewData['url'];
        $this->assertStringStartsWith('https://eventpos.online/reset-password?token=tok123', $url);
        $this->assertStringContainsString('email=cliente%40ejemplo.com', $url);
        $this->assertStringNotContainsString('localhost', $url);
    }
}
