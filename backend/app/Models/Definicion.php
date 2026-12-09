<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Definición de un parámetro operativo (config.definiciones). Solo lectura en el panel: los cambios pasan por los servicios de app/Dominio. */
class Definicion extends Model
{
    protected $table = 'config.definiciones';

    public $timestamps = false;

    protected $primaryKey = 'clave';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['alcances' => \App\Casts\ArregloPg::class, 'por_defecto' => 'array'];
    }
}
