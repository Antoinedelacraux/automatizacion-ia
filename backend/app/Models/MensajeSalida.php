<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mensaje de la cola de salida (notif.mensajes_salida, ADR-004). Solo lectura: los cambios pasan por ServicioCola. */
class MensajeSalida extends Model
{
    protected $table = 'notif.mensajes_salida';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'programado_para' => 'datetime', 'enviado_en' => 'datetime',
            'proximo_intento' => 'datetime', 'es_prueba' => 'boolean'];
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }
}
