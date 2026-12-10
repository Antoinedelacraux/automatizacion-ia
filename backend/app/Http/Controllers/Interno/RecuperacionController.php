<?php

namespace App\Http\Controllers\Interno;

use App\Dominio\Entrada\ServicioRecuperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Recuperación de mensajes perdidos (contrato C11, CA-W05). La llama ap__wa_recuperar. */
class RecuperacionController
{
    public function __construct(private readonly ServicioRecuperacion $recuperacion) {}

    public function ventana(): JsonResponse
    {
        return response()->json($this->recuperacion->ventana());
    }

    public function faltantes(Request $request): JsonResponse
    {
        $d = $request->validate([
            'ejecucion_id' => ['required', 'integer', 'min:1'],
            'canal' => ['required', 'in:whatsapp'],
            'instancia' => ['required', 'string', 'max:100'],
            'ids' => ['present', 'array', 'max:'.ServicioRecuperacion::MAX_IDS],
            'ids.*' => ['required', 'string', 'max:200'],
            'truncado' => ['sometimes', 'boolean'],
        ]);
        try {
            return response()->json($this->recuperacion->faltantes((int) $d['ejecucion_id'], $d['canal'], $d['instancia'],
                $d['ids'], (bool) ($d['truncado'] ?? false)));
        } catch (\InvalidArgumentException) {
            return response()->json(['error' => 'ejecucion_desconocida'], 404);
        }
    }
}
