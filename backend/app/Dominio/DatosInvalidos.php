<?php

namespace App\Dominio;

/**
 * Una operación del panel no cumple una regla de negocio o de validación. Lleva los mensajes por campo
 * (campo => mensaje) para mostrarlos junto al formulario; el campo '' es un error general.
 */
class DatosInvalidos extends \RuntimeException
{
    /** @param array<string,string> $errores */
    public function __construct(public readonly array $errores)
    {
        parent::__construct(implode(' ', $errores));
    }

    public static function en(string $campo, string $mensaje): self
    {
        return new self([$campo => $mensaje]);
    }
}
