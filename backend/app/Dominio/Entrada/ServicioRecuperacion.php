<?php

namespace App\Dominio\Entrada;

use App\Dominio\Parametros\ServicioParametros;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Recuperación de mensajes de WhatsApp que no llegaron por el webhook (CA-W05, contrato C11, ADR-020). n8n
 * (ap__wa_recuperar) pide la ventana, busca en Evolution los mensajes de esa ventana y pregunta cuáles faltan;
 * reinyecta solo esos en ap__wa_entrada, que los procesa como cualquier mensaje (idempotencia por provider_message_id).
 *
 * Cada corrida es una fila de core.tareas_ejecuciones: la abre ventana() y la cierra faltantes() (una vez por instancia).
 * Si nada la cierra (Evolution caída, ninguna instancia conectada, el flujo falló), la corrida siguiente la marca como
 * error «sin_cierre» y la pantalla Sistema lo muestra.
 */
class ServicioRecuperacion
{
    public const MAX_IDS = 1000;

    /** Faltantes por instancia y corrida: la reinyección va de a uno por segundo y debe caber en la ejecución de n8n. */
    public const MAX_REINYECCION = 200;

    /** Un mensaje que quedó en «recibido» se reintenta solo durante este tiempo: si falla siempre, no se repite más. */
    public const REPROCESO_MAX_MIN = 30;

    private const SIN_CIERRE_MIN = 15;

    public function __construct(private readonly ServicioParametros $parametros) {}

    /** @return array{activa:bool, motivo?:string, ejecucion_id?:int, desde?:string, hasta?:string} instantes ISO 8601 UTC */
    public function ventana(): array
    {
        if (! (bool) $this->parametros->valor('automatizacion.recuperacion.activa')) {
            return ['activa' => false, 'motivo' => 'automatizacion_desactivada'];
        }
        $ventana = (int) $this->parametros->valor('recuperacion.ventana_min');
        $margen = (int) $this->parametros->valor('recuperacion.margen_min');
        if ($ventana <= $margen) {
            DB::table('core.error_log')->insert(['origen' => 'backend', 'detalle_origen' => 'recuperacion',
                'error' => 'recuperacion.ventana_min debe ser mayor que recuperacion.margen_min']);

            return ['activa' => false, 'motivo' => 'ventana_invalida'];
        }

        DB::table('core.tareas_ejecuciones')->where('tarea', 'recuperacion')->where('estado', 'en_curso')
            ->where('iniciada_en', '<', DB::raw("now() - make_interval(mins => ".self::SIN_CIERRE_MIN.')'))
            ->update(['estado' => 'error', 'terminada_en' => DB::raw('clock_timestamp()'),
                'resumen' => DB::raw("coalesce(resumen, '{}'::jsonb) || '{\"motivo\": \"sin_cierre\"}'::jsonb")]);
        $ejecucion = (int) DB::table('core.tareas_ejecuciones')->insertGetId([
            'tarea' => 'recuperacion', 'estado' => 'en_curso',
            'resumen' => json_encode(['instancias' => 0, 'revisados' => 0, 'faltantes' => 0, 'truncado' => false]),
        ]);
        $ahora = Carbon::now('UTC');

        return [
            'activa' => true,
            'ejecucion_id' => $ejecucion,
            'desde' => $ahora->copy()->subMinutes($ventana)->format('Y-m-d\TH:i:s\Z'),
            'hasta' => $ahora->copy()->subMinutes($margen)->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * Ids del proveedor que el backend no tiene, o que quedaron en «recibido» hace poco (un intento anterior falló
     * antes de terminar), en el orden recibido y hasta MAX_REINYECCION. Suma las cantidades a la corrida (sin ids).
     *
     * @param  list<string>  $ids  del más antiguo al más nuevo
     * @param  bool  $truncado  Evolution tenía más mensajes en la ventana que los de la página leída
     * @return array{faltantes:list<string>}
     */
    public function faltantes(int $ejecucionId, string $canal, string $instancia, array $ids, bool $truncado = false): array
    {
        $ids = array_values(array_unique($ids));
        $presentes = $ids === [] ? [] : DB::table('core.inbound_messages')
            ->where('canal', $canal)->where('instancia', $instancia)->whereIn('provider_message_id', $ids)
            ->where(fn ($q) => $q->where('estado', '<>', 'recibido')
                ->orWhere('recibido_en', '<', DB::raw("now() - make_interval(mins => ".self::REPROCESO_MAX_MIN.')')))
            ->pluck('provider_message_id')->all();
        $faltantes = array_values(array_diff($ids, $presentes));
        $reinyectar = array_slice($faltantes, 0, self::MAX_REINYECCION);

        DB::transaction(function () use ($ejecucionId, $ids, $faltantes, $truncado) {
            $e = DB::table('core.tareas_ejecuciones')->where('id', $ejecucionId)->where('tarea', 'recuperacion')
                ->lockForUpdate()->first();
            if ($e === null) {
                throw new \InvalidArgumentException("No existe la corrida de recuperación {$ejecucionId}");
            }
            $r = json_decode($e->resumen ?? '{}', true) ?: [];
            DB::table('core.tareas_ejecuciones')->where('id', $ejecucionId)->update([
                'estado' => 'ok', 'terminada_en' => DB::raw('clock_timestamp()'),
                'resumen' => json_encode([
                    'instancias' => ($r['instancias'] ?? 0) + 1,
                    'revisados' => ($r['revisados'] ?? 0) + count($ids),
                    'faltantes' => ($r['faltantes'] ?? 0) + count($faltantes),
                    'truncado' => ($r['truncado'] ?? false) || $truncado || count($faltantes) > self::MAX_REINYECCION,
                ]),
            ]);
        });

        return ['faltantes' => $reinyectar];
    }
}
