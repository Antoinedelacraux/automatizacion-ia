<?php

namespace App\Http\Controllers\Interno;

use App\Dominio\Llegadas\ServicioLlegadas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Foto de llegada subida por n8n (contrato C8). La validación del contenido real la hace el dominio. */
class EvidenciasController
{
    public function __construct(private readonly ServicioLlegadas $llegadas) {}

    public function __invoke(Request $request): JsonResponse
    {
        $maxKb = (int) config('plataforma.media_max_mb', 10) * 1024;
        $d = $request->validate([
            'inbound_message_id' => ['required', 'integer', 'min:1'],
            'mime' => ['required', 'in:'.implode(',', array_keys(ServicioLlegadas::MIMES))],
            'archivo' => ['required', 'file', "max:{$maxKb}"],
        ]);
        $r = $this->llegadas->guardar((int) $d['inbound_message_id'], $d['mime'], (string) file_get_contents($request->file('archivo')->getRealPath()));

        return response()->json($r, $r['estado'] === 'rechazada' ? 422 : 200);
    }
}
