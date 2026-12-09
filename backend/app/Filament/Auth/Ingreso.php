<?php

namespace App\Filament\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Inicio de sesión con bloqueo por cuenta (CA-P01): 5 intentos fallidos con el mismo correo bloquean esa cuenta
 * 15 minutos, aunque cambie la IP. Se suma al límite por IP de Filament (5 por minuto).
 */
class Ingreso extends Login
{
    public const INTENTOS = 5;

    public const BLOQUEO_S = 900;

    public static function claveBloqueo(string $email): string
    {
        return 'panel:ingreso:'.hash('sha256', mb_strtolower(trim($email)));
    }

    public function authenticate(): ?LoginResponse
    {
        $clave = self::claveBloqueo((string) ($this->data['email'] ?? ''));
        if (RateLimiter::tooManyAttempts($clave, self::INTENTOS)) {
            Notification::make()->danger()->title('Cuenta bloqueada temporalmente')
                ->body('Demasiados intentos fallidos. Vuelve a intentarlo en '.max(1, (int) ceil(RateLimiter::availableIn($clave) / 60)).' min.')
                ->send();

            return null;
        }

        try {
            $respuesta = parent::authenticate();
        } catch (ValidationException $e) {
            RateLimiter::hit($clave, self::BLOQUEO_S);
            throw $e;
        }
        if ($respuesta !== null) {
            RateLimiter::clear($clave);
        }

        return $respuesta;
    }
}
