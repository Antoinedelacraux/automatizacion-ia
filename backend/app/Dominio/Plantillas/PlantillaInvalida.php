<?php

namespace App\Dominio\Plantillas;

/** La plantilla no se puede guardar; $errores lista los motivos para mostrarlos en el panel. */
class PlantillaInvalida extends \DomainException
{
    /** @param list<string> $errores */
    public function __construct(public readonly array $errores)
    {
        parent::__construct(implode(' ', $errores));
    }
}
