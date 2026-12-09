<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Persona (registradores, conductores, jefes, administradores). Solo lectura en el panel: los cambios pasan por los servicios de app/Dominio. */
class Persona extends Model
{
    protected $table = 'iam.personas';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'es_prueba' => 'boolean', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }
}
