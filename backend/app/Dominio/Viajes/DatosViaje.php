<?php

namespace App\Dominio\Viajes;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Datos de un viaje con los nombres del catálogo de variables (notif.variables) para las plantillas. */
final class DatosViaje
{
    private const ESTADOS = [
        'EN_TRANSITO' => 'En tránsito', 'LLEGADA_PENDIENTE' => 'Llegada pendiente',
        'LLEGADA_CONFIRMADA' => 'Llegada confirmada', 'CERRADO_AUTOMATICAMENTE' => 'Cerrado automáticamente',
        'CANCELADO' => 'Cancelado',
    ];

    public static function de(string $viajeId): array
    {
        $v = DB::table('transporte.viajes as v')
            ->join('transporte.fundos as f', 'f.id', '=', 'v.fundo_id')
            ->join('transporte.destinos as d', 'd.id', '=', 'v.destino_id')
            ->join('transporte.vehiculos as ve', 've.id', '=', 'v.vehiculo_id')
            ->where('v.id', $viajeId)
            ->first(['v.*', 'f.codigo as fundo', 'd.codigo as destino', 've.placa_display']);
        $salida = CarbonImmutable::parse($v->fecha_salida)->setTimezone('America/Lima');

        $lotes = DB::table('transporte.viaje_lotes as l')
            ->join('transporte.variedades as va', 'va.id', '=', 'l.variedad_id')
            ->where('l.viaje_id', $viajeId)->where('l.eliminado', false)->orderBy('l.orden')
            ->get(['l.lote_codigo', 'va.nombre', 'l.jabas', 'l.parihuelas'])
            ->map(fn ($l) => ['lote' => $l->lote_codigo, 'variedad' => $l->nombre,
                'jabas' => (int) $l->jabas, 'parihuelas' => (int) $l->parihuelas])
            ->all();

        return [
            'codigo_viaje' => $v->codigo,
            'placa' => $v->placa_display,
            'marca' => $v->marca_informada ?? '',
            'conductor' => $v->conductor_informado,
            'licencia' => $v->licencia_informada ?? '',
            'fundo' => $v->fundo,
            'destino' => $v->destino,
            'fecha_salida' => $salida->format('d/m/Y'),
            'hora_salida' => $salida->format('H:i'),
            'lotes' => $lotes,
            'total_jabas' => (int) $v->total_jabas,
            'total_parihuelas' => (int) $v->total_parihuelas,
            'total_ganchos' => (int) $v->ganchos,
            'total_cobertores' => (int) $v->cobertores,
            'estado_viaje' => self::ESTADOS[$v->estado] ?? $v->estado,
        ];
    }
}
