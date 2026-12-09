<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ruta fundo → destino con tiempo estimado. Solo lectura en el panel: los cambios pasan por los servicios de app/Dominio. */
class Ruta extends Model
{
    protected $table = 'transporte.rutas';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'tiempo_estimado_min' => 'integer'];
    }

    public function fundo(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Fundo::class);
    }

    public function destino(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Destino::class);
    }
}
