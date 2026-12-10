<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lote de un viaje. Solo lectura en el panel. */
class ViajeLote extends Model
{
    protected $table = 'transporte.viaje_lotes';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['eliminado' => 'boolean', 'jabas' => 'integer', 'parihuelas' => 'integer'];
    }

    public function variedad(): BelongsTo
    {
        return $this->belongsTo(Variedad::class);
    }
}
