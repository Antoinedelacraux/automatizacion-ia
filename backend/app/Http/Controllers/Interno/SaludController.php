<?php

namespace App\Http\Controllers\Interno;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** Estado para n8n y el monitor. Sin datos personales. */
class SaludController
{
    public function __invoke(): JsonResponse
    {
        try {
            $fila = DB::selectOne(
                "SELECT now() AS ahora,
                        (SELECT count(*) FROM notif.mensajes_salida WHERE estado IN ('pendiente','reintentar')) AS cola_pendiente,
                        (SELECT count(*) FROM notif.mensajes_salida WHERE estado = 'incierto') AS cola_incierta"
            );
            $bd = 'ok';
        } catch (\Throwable) {
            $fila = null;
            $bd = 'error';
        }

        return response()->json([
            'estado' => $bd === 'ok' ? 'ok' : 'degradado',
            'bd' => $bd,
            'modos' => ['whatsapp' => config('plataforma.whatsapp_mode'), 'ia' => config('plataforma.ai_mode')],
            'cola' => $fila ? ['pendiente' => (int) $fila->cola_pendiente, 'incierta' => (int) $fila->cola_incierta] : null,
            'hora' => $fila?->ahora,
        ], $bd === 'ok' ? 200 : 503);
    }
}
