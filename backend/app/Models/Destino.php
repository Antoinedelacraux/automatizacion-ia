<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Destino (catálogo). Solo lectura en el panel: los cambios pasan por los servicios de app/Dominio. */
class Destino extends Model
{
    protected $table = 'transporte.destinos';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['alias' => \App\Casts\ArregloPg::class, 'activo' => 'boolean'];
    }
}
