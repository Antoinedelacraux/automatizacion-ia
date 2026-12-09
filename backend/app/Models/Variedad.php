<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Variedad (catálogo). Solo lectura en el panel: los cambios pasan por los servicios de app/Dominio. */
class Variedad extends Model
{
    protected $table = 'transporte.variedades';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['alias' => \App\Casts\ArregloPg::class, 'activo' => 'boolean'];
    }
}
