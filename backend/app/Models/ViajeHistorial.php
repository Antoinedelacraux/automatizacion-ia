<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Historial de un viaje (una fila por campo cambiado). Solo lectura. */
class ViajeHistorial extends Model
{
    protected $table = 'transporte.viaje_historial';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'actor_id');
    }
}
