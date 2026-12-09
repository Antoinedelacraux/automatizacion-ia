<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Conductor (licencia y persona con su número). Solo lectura en el panel: los cambios pasan por los servicios de app/Dominio. */
class Conductor extends Model
{
    protected $table = 'transporte.conductores';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'created_at' => 'datetime'];
    }

    public function persona(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
