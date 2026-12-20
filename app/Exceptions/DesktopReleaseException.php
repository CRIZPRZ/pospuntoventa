<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/** Error con mensaje en español para mostrar tal cual en el panel del instalable. */
class DesktopReleaseException extends \RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
