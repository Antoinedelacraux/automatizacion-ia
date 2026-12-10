<?php

namespace App\Http\Controllers\Interno;

use App\Dominio\Entrada\ServicioEntrada;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Mensajes entrantes (contrato C2 → C3) y resultados de la IA (contrato C4). */
class MensajesController
{
    public function __construct(private readonly ServicioEntrada $entrada) {}

    public function recibir(Request $request): JsonResponse
    {
        $m = $request->validate([
            'canal' => ['required', 'in:whatsapp,telegram'],
            'instancia' => ['required', 'string', 'max:100'],
            'provider_message_id' => ['required', 'string', 'max:200'],
            'remitente' => ['required', 'array'],
            'remitente.tipo' => ['required', 'in:phone,lid,chat_id'],
            'remitente.id' => ['required', 'string', 'max:100'],
            'remitente.alt_id' => ['present', 'nullable', 'string', 'max:100'],
            'tipo' => ['required', 'in:texto,imagen,edicion,otro'],
            'texto' => ['present', 'nullable', 'string', 'max:4000'],
            'media' => ['present', 'nullable', 'array'],
            'media.mime' => ['required_with:media', 'string', 'max:100'],
            'media.bytes' => ['nullable', 'integer', 'min:0'],
            'enviado_en' => ['required', 'date'],
            'payload_crudo' => ['present', 'array'],
            'recuperado' => ['sometimes', 'boolean'],   // reinyectado por ap__wa_recuperar (C11)
        ]);
        $m['payload_crudo'] = $request->input('payload_crudo');   // se guarda completo (se purga a los 90 días)

        return response()->json($this->entrada->recibir($m));
    }

    public function resultadoIA(Request $request): JsonResponse
    {
        $d = $request->validate([
            'llamada_id' => ['required', 'integer', 'min:1'],
            'ok' => ['required', 'boolean'],
            'contenido' => ['nullable', 'string', 'max:100000'],
            'usage' => ['nullable', 'array'],
            'usage.*' => ['nullable', 'integer', 'min:0'],
            'latencia_ms' => ['nullable', 'integer', 'min:0'],
            'error' => ['nullable', 'string', 'max:2000'],
        ]);

        $r = $this->entrada->resultadoIA((int) $d['llamada_id'], (bool) $d['ok'], $d['contenido'] ?? null,
            $d['usage'] ?? [], $d['latencia_ms'] ?? null, $d['error'] ?? null);

        return response()->json($r, ($r['motivo'] ?? null) === 'no_existe' ? 404 : 200);
    }
}
