<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Vehículo. Solo lectura en el panel: los cambios pasan por los servicios de app/Dominio. */
class Vehiculo extends Model
{
    protected $table = 'transporte.vehiculos';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'created_at' => 'datetime'];
    }
}
