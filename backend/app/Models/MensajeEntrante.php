<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mensaje recibido por WhatsApp (core.inbound_messages). Solo lectura en el panel. */
class MensajeEntrante extends Model
{
    protected $table = 'core.inbound_messages';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['payload_crudo', 'remitente_id', 'remitente_alt_id'];

    protected function casts(): array
    {
        return ['recibido_en' => 'datetime', 'enviado_en' => 'datetime', 'resultado' => 'array'];
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id');
    }
}
