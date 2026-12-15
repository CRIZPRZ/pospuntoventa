<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Sanctum actualiza `last_used_at` en CADA petición autenticada: una escritura
 * en MySQL por clic de cada usuario. Solo lo guardamos si pasaron 5 minutos
 * desde la última vez; el resto de los cambios se guardan normal.
 */
class PersonalAccessToken extends SanctumToken
{
    protected $table = 'personal_access_tokens';

    protected static function booted(): void
    {
        static::updating(function (self $token) {
            if (array_diff(array_keys($token->getDirty()), ['last_used_at', 'updated_at']) === []) {
                $anterior = $token->getOriginal('last_used_at');
                if ($anterior && now()->diffInSeconds($anterior, true) < 300) {
                    return false;
                }
            }
        });
    }
}
