<?php

namespace App\Casts;

use App\Dominio\Catalogos\ServicioCatalogos;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** Columna text[] de PostgreSQL como arreglo de PHP. */
class ArregloPg implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        return ServicioCatalogos::leerArregloPg($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return ServicioCatalogos::arregloPg(array_values((array) $value));
    }
}
