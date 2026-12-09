<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Plantilla de un tipo de notificación y audiencia (rol). Solo lectura: los cambios pasan por ServicioPlantillas. */
class Plantilla extends Model
{
    protected $table = 'notif.plantillas';

    public $timestamps = false;

    public function versiones(): HasMany
    {
        return $this->hasMany(PlantillaVersion::class, 'plantilla_id');
    }

    public function publicada(): BelongsTo
    {
        return $this->belongsTo(PlantillaVersion::class, 'version_publicada_id');
    }
}
