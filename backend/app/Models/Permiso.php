<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Permiso del catálogo (iam.permisos). Solo lectura en el panel: los cambios pasan por los servicios de app/Dominio. */
class Permiso extends Model
{
    protected $table = 'iam.permisos';

    public $timestamps = false;

    protected $primaryKey = 'codigo';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['por_fundo' => 'boolean'];
    }
}
