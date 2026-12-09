<?php

namespace App\Http\Controllers\Interno;

use App\Dominio\Cola\MensajeNoEncontrado;
use App\Dominio\Cola\ServicioCola;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Cola de salida para el despachador de n8n (contrato C9 de docs/contratos-json.md). */
class SalidaController
{
    public function __construct(private readonly ServicioCola $cola) {}

    public function reclamar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'canal' => ['sometimes', 'string', 'in:whatsapp'],
            'limite' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($this->cola->reclamar($datos['canal'] ?? 'whatsapp', $datos['limite'] ?? null));
    }

    public function resultado(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate([
            'estado' => ['required', 'string', 'in:enviado,simulado,error_transitorio,error_permanente'],
            'intento' => ['required', 'integer', 'min:1', 'max:100'],
            'provider_message_id' => ['nullable', 'required_if:estado,enviado', 'string', 'max:200'],
            'error' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $r = $this->cola->registrarResultado($id, $datos['estado'], (int) $datos['intento'], $datos['provider_message_id'] ?? null, $datos['error'] ?? null);
        } catch (MensajeNoEncontrado) {
            return response()->json(['error' => 'no_encontrado'], 404);
        }

        return response()->json($r);
    }
}
