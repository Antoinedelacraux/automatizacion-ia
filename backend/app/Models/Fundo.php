<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Fundo (catálogo). Solo lectura en el panel: los cambios pasan por los servicios de app/Dominio. */
class Fundo extends Model
{
    protected $table = 'transporte.fundos';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['alias' => \App\Casts\ArregloPg::class, 'activo' => 'boolean'];
    }
}
