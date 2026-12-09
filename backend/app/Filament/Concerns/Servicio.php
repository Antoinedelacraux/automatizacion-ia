<?php

namespace App\Filament\Concerns;

use App\Dominio\DatosInvalidos;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;

/** Puente entre el panel y los servicios de dominio: actor, IP y errores de regla visibles en el formulario. */
final class Servicio
{
    public static function actor(): int
    {
        $id = auth()->user()?->persona_id;
        if ($id === null) {
            abort(403);
        }

        return (int) $id;
    }

    public static function ip(): ?string
    {
        return request()->ip();
    }

    /**
     * Ejecuta una operación del dominio. Si viola una regla: notificación con el detalle y, en formularios de página
     * ($prefijo = 'data'), el error junto al campo; en ventanas modales, la ventana queda abierta.
     */
    public static function ejecutar(callable $operacion, ?string $prefijo = null): mixed
    {
        try {
            return $operacion();
        } catch (DatosInvalidos $e) {
            Notification::make()->danger()->title('No se guardó')->body(implode("\n", $e->errores))->persistent()->send();
            if ($prefijo !== null) {
                $porCampo = [];
                foreach ($e->errores as $campo => $mensaje) {
                    $porCampo[$campo === '' ? "{$prefijo}.nombre" : "{$prefijo}.{$campo}"] = $mensaje;
                }
                throw ValidationException::withMessages($porCampo);
            }
            throw new Halt;
        }
    }
}
