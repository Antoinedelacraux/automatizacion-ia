<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Foto de llegada (transporte.evidencias, ADR-008). Solo lectura desde el panel: la escribe ServicioLlegadas. */
class Evidencia extends Model
{
    use HasUuids;

    protected $table = 'transporte.evidencias';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['recibida_en' => 'datetime', 'asociada_en' => 'datetime'];
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }
}
