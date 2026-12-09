<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Versión inmutable de una plantilla (borrador, publicada o archivada). */
class PlantillaVersion extends Model
{
    protected $table = 'notif.plantilla_versiones';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'version' => 'integer'];
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'creado_por');
    }
}
