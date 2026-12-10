<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Viaje. Solo lectura en el panel: las correcciones pasan por ServicioOperaciones (mismas reglas que WhatsApp). */
class Viaje extends Model
{
    protected $table = 'transporte.viajes';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['fecha_salida' => 'datetime', 'llegada_en' => 'datetime', 'created_at' => 'datetime', 'version' => 'integer'];
    }

    public function fundo(): BelongsTo
    {
        return $this->belongsTo(Fundo::class);
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(Destino::class);
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(Conductor::class);
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class);
    }

    /** Lotes vigentes (los eliminados quedan en el historial). */
    public function lotes(): HasMany
    {
        return $this->hasMany(ViajeLote::class)->where('eliminado', false)->orderBy('orden');
    }

    public function evidencias(): HasMany
    {
        return $this->hasMany(Evidencia::class, 'viaje_id')->where('estado', 'asociada');
    }

    public function historial(): HasMany
    {
        return $this->hasMany(ViajeHistorial::class);
    }
}
