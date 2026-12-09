<?php

namespace App\Http\Controllers\Interno;

use App\Dominio\Notificaciones\ServicioNotificaciones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Errores de los workflows (ap__error_handler): core.error_log + alerta sistema.alerta a los suscritos. */
class ErroresController
{
    public function __construct(private readonly ServicioNotificaciones $notificaciones) {}

    public function __invoke(Request $request): JsonResponse
    {
        $d = $request->validate([
            'workflow' => ['required', 'string', 'max:200'],
            'nodo' => ['nullable', 'string', 'max:200'],
            'mensaje' => ['required', 'string', 'max:2000'],
            'ejecucion_id' => ['required', 'string', 'max:100'],
        ]);

        $id = DB::table('core.error_log')->insertGetId([
            'origen' => 'n8n', 'detalle_origen' => $d['workflow'], 'n8n_execution_id' => $d['ejecucion_id'],
            'error' => $d['mensaje'],
            'detalle' => json_encode(['nodo' => $d['nodo'] ?? null], JSON_UNESCAPED_UNICODE),
        ]);
        // una alerta por ejecución fallida (el dedupe_key evita repetirla si n8n reintenta)
        $avisados = $this->notificaciones->difundir('sistema.alerta', null, "n8n:{$d['ejecucion_id']}", [
            'titulo' => "Falló {$d['workflow']}",
            'detalle' => ($d['nodo'] ? "Nodo {$d['nodo']}: " : '').mb_substr($d['mensaje'], 0, 300),
        ]);

        return response()->json(['registrado' => true, 'error_id' => (int) $id, 'alertas_encoladas' => $avisados]);
    }
}
