<?php

namespace App\Dominio\Llegadas;

use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Viajes\DatosViaje;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Seguimiento y cierre automático (RN-6, ADR-011): tarea programada que n8n llama cada 5 min
 * (POST /interno/tareas/seguimiento, contrato C10). Sin ejecuciones abiertas ni IA (CA-G09): cada viaje guarda
 * `proximo_seguimiento_en` y la tarea hace el paso que toca. Cada mensaje tiene clave de idempotencia
 * (`viaje:<id>:recordatorio:<n>`, `viaje:<id>:alerta_demora`, `viaje:<id>:cierre`), así que repetir la tarea no
 * duplica nada (CA-G05). El horario (CA-G07) lo aplica la cola: los tipos que respetan horario se programan para
 * el inicio del siguiente.
 */
class ServicioSeguimiento
{
    /** Viajes por ejecución: acota la duración; lo que quede se atiende en la siguiente. */
    private const LOTE = 200;

    /** Clave del candado de la tarea (pg_try_advisory_lock): dos ejecuciones a la vez no se pisan. */
    private const CANDADO = 731_001;

    public function __construct(
        private readonly ServicioParametros $parametros,
        private readonly ServicioNotificaciones $notificaciones,
        private readonly ServicioLlegadas $llegadas,
    ) {}

    /** @return array{estado:string, resumen?:array} */
    public function ejecutar(): array
    {
        if (! (bool) $this->parametros->valor('automatizacion.seguimiento.activa')) {   // CA-G08 global
            $this->registrarEjecucion('omitida', ['motivo' => 'automatizacion_desactivada']);

            return ['estado' => 'omitida'];
        }
        if (! DB::selectOne('SELECT pg_try_advisory_lock(?) AS ok', [self::CANDADO])->ok) {
            $this->registrarEjecucion('omitida', ['motivo' => 'otra_ejecucion_en_curso']);

            return ['estado' => 'omitida'];
        }
        $resumen = ['a_pendiente' => 0, 'recordatorios' => 0, 'alertas' => 0, 'cierres' => 0, 'fotos_liberadas' => 0,
            'descargas_fallidas' => 0, 'errores' => 0];
        $ejecucion = null;
        try {
            $ejecucion = (int) DB::table('core.tareas_ejecuciones')->insertGetId(['tarea' => 'seguimiento', 'estado' => 'en_curso']);
            $resumen['fotos_liberadas'] = $this->llegadas->liberarElecciones();
            $resumen['descargas_fallidas'] = $this->llegadas->cerrarDescargasFallidas();
            $ahora = CarbonImmutable::now();
            // CA-G08 por fundo: los viajes de fundos con la automatización apagada no se tocan
            $apagados = DB::table('transporte.fundos')->pluck('id')
                ->filter(fn ($f) => ! (bool) $this->parametros->valor('automatizacion.seguimiento.activa', (int) $f))->values()->all();
            $ids = DB::table('transporte.viajes')->whereIn('estado', ['EN_TRANSITO', 'LLEGADA_PENDIENTE'])
                ->whereNotNull('proximo_seguimiento_en')->where('proximo_seguimiento_en', '<=', $ahora->toIso8601String())
                ->when($apagados !== [], fn ($q) => $q->whereNotIn('fundo_id', $apagados))
                ->orderBy('proximo_seguimiento_en')->limit(self::LOTE)->pluck('id');
            foreach ($ids as $id) {
                try {
                    foreach (DB::transaction(fn () => $this->paso((string) $id, $ahora)) as $k => $n) {
                        $resumen[$k] += $n;
                    }
                } catch (\Throwable $e) {
                    // M4 (QA 3.7): un viaje con problemas no detiene a los demás; se reintenta en 30 min
                    $resumen['errores']++;
                    DB::table('core.error_log')->insert(['origen' => 'backend', 'detalle_origen' => 'seguimiento',
                        'error' => mb_substr("viaje {$id}: ".$e::class.': '.$e->getMessage(), 0, 500)]);
                    DB::table('transporte.viajes')->where('id', $id)->whereIn('estado', ['EN_TRANSITO', 'LLEGADA_PENDIENTE'])
                        ->update(['proximo_seguimiento_en' => $ahora->addMinutes(30)->toIso8601String()]);
                }
            }
            DB::table('core.tareas_ejecuciones')->where('id', $ejecucion)->update([
                'estado' => 'ok', 'terminada_en' => DB::raw('clock_timestamp()'), 'resumen' => json_encode($resumen)]);
        } catch (\Throwable $e) {
            DB::table('core.tareas_ejecuciones')->where('id', $ejecucion ?? 0)->update([
                'estado' => 'error', 'terminada_en' => DB::raw('clock_timestamp()'),
                'resumen' => json_encode($resumen + ['error' => mb_substr($e::class.': '.$e->getMessage(), 0, 300)])]);
            throw $e;
        } finally {
            DB::select('SELECT pg_advisory_unlock(?)', [self::CANDADO]);
        }

        return ['estado' => 'ok', 'resumen' => $resumen];
    }

    /** Un viaje: transición, recordatorio, alerta o cierre, y el próximo momento a revisar. */
    private function paso(string $id, CarbonImmutable $ahora): array
    {
        $r = ['a_pendiente' => 0, 'recordatorios' => 0, 'alertas' => 0, 'cierres' => 0];
        // SKIP LOCKED: si una foto o una corrección lo está modificando, se atiende en la siguiente ejecución
        $v = DB::selectOne('SELECT * FROM transporte.viajes WHERE id = ? FOR UPDATE SKIP LOCKED', [$id]);
        if ($v === null || ! in_array($v->estado, ['EN_TRANSITO', 'LLEGADA_PENDIENTE'], true)
            || $v->proximo_seguimiento_en === null || CarbonImmutable::parse($v->proximo_seguimiento_en)->greaterThan($ahora)) {
            return $r;
        }
        $p = $this->parametrosDe($v);
        $salida = CarbonImmutable::parse($v->fecha_salida);
        $vence = $salida->addMinutes($p['estimado'] + $p['tolerancia']);
        $cierre = $salida->addHours($p['cierre_h']);
        $alerta = $vence->addMinutes($p['alerta_min']);

        // RN-6.5: cierre automático, sin hora de llegada ni tiempo de traslado (CA-G04)
        if ($ahora->greaterThanOrEqualTo($cierre)) {
            $this->cambiarEstado($v, 'CERRADO_AUTOMATICAMENTE', [
                'cierre_motivo' => 'tiempo_maximo', 'cerrado_en' => $ahora->toIso8601String(), 'proximo_seguimiento_en' => null,
            ], "Sin foto de llegada en {$p['cierre_h']} h");
            $this->notificaciones->difundir('viaje.cierre_automatico', (int) $v->fundo_id, "viaje:{$v->id}:cierre",
                DatosViaje::de($v->id) + ['cierre_motivo' => "Sin evidencia en {$p['cierre_h']} h", 'horas_sin_evidencia' => (string) $p['cierre_h']],
                $v->id);
            $r['cierres']++;

            return $r;
        }

        $estado = $v->estado;
        if ($estado === 'EN_TRANSITO' && $ahora->greaterThanOrEqualTo($vence)) {   // RN-6.2 / CA-G01
            $this->cambiarEstado($v, 'LLEGADA_PENDIENTE', [], 'Venció el tiempo estimado más la tolerancia');
            $estado = 'LLEGADA_PENDIENTE';
            $r['a_pendiente']++;
        }

        $enviados = (int) $v->recordatorios_enviados;
        $alertaEn = $v->alerta_demora_en;
        $persona = DB::table('transporte.conductores as c')->join('iam.personas as p', 'p.id', '=', 'c.persona_id')
            ->where('c.id', $v->conductor_id)->where('p.activo', true)->value('p.id');
        if ($estado === 'LLEGADA_PENDIENTE') {
            // RN-6.3: recordatorios numerados cada intervalo hasta el máximo (CA-G02). Si la tarea se atrasó, solo se
            // envía el último que corresponde (no una ráfaga). RN-6.7: sin número del conductor no hay recordatorios.
            $debidos = min($p['max'], intdiv((int) $vence->diffInMinutes($ahora), max(1, $p['intervalo'])) + 1);
            if ($persona !== null && $enviados < $debidos) {
                $enviados = $debidos;
                $this->notificaciones->alActor('viaje.recordatorio', (int) $persona, null, "viaje:{$v->id}:recordatorio:{$enviados}",
                    DatosViaje::de($v->id) + ['numero_recordatorio' => (string) $enviados], $v->id, (int) $v->fundo_id);
                $r['recordatorios']++;
            }
            // RN-6.4: una sola alerta de demora al umbral (CA-G03)
            if ($alertaEn === null && $ahora->greaterThanOrEqualTo($alerta)) {
                $demora = (int) $salida->addMinutes($p['estimado'])->diffInMinutes($ahora);
                $this->notificaciones->difundir('viaje.alerta_demora', (int) $v->fundo_id, "viaje:{$v->id}:alerta_demora",
                    DatosViaje::de($v->id) + ['minutos_demora' => (string) $demora], $v->id);
                $alertaEn = $ahora->toIso8601String();
                $r['alertas']++;
            }
        }

        // próximo momento: el más cercano entre vencimiento, recordatorio, alerta y cierre
        $pendientes = [$cierre];
        if ($estado === 'EN_TRANSITO') {
            $pendientes[] = $vence;
        } else {
            if ($persona !== null && $enviados < $p['max']) {
                $pendientes[] = $vence->addMinutes($enviados * $p['intervalo']);
            }
            if ($alertaEn === null) {
                $pendientes[] = $alerta;
            }
        }
        $proximo = collect($pendientes)->map(fn ($t) => $t->lessThan($ahora) ? $ahora->addMinute() : $t)
            ->sortBy(fn ($t) => $t->getTimestamp())->first();
        // solo columnas de seguimiento: no sube la versión del viaje (migración 007)
        DB::table('transporte.viajes')->where('id', $v->id)->update([
            'recordatorios_enviados' => $enviados, 'alerta_demora_en' => $alertaEn,
            'proximo_seguimiento_en' => $proximo->toIso8601String(),
        ]);

        return $r;
    }

    /** RN-6.1: ruta (tiempo estimado) → destino → fundo → global. */
    private function parametrosDe(object $v): array
    {
        $f = (int) $v->fundo_id;
        $d = (int) $v->destino_id;
        $ruta = $v->ruta_id === null ? null : (int) $v->ruta_id;
        $estimadoRuta = $ruta === null ? null : DB::table('transporte.rutas')->where('id', $ruta)->value('tiempo_estimado_min');

        return [
            'estimado' => (int) ($estimadoRuta ?? $this->parametros->valor('seguimiento.tiempo_estimado_min', $f, $d)),
            'tolerancia' => (int) $this->parametros->valor('seguimiento.tolerancia_min', $f, $d, $ruta),
            'intervalo' => (int) $this->parametros->valor('seguimiento.recordatorio_intervalo_min', $f, $d, $ruta),
            'max' => (int) $this->parametros->valor('seguimiento.recordatorios_max', $f, $d, $ruta),
            'alerta_min' => (int) $this->parametros->valor('seguimiento.alerta_tras_min', $f, $d, $ruta),
            'cierre_h' => (int) $this->parametros->valor('seguimiento.cierre_tras_h', $f, $d, $ruta),
        ];
    }

    private function cambiarEstado(object $v, string $estado, array $extra, string $nota): void
    {
        DB::table('transporte.viajes')->where('id', $v->id)->update(['estado' => $estado] + $extra);
        DB::table('transporte.viaje_historial')->insert([
            'viaje_id' => $v->id, 'version' => DB::table('transporte.viajes')->where('id', $v->id)->value('version'),
            'accion' => 'CAMBIO_ESTADO', 'campo' => 'estado', 'valor_anterior' => $v->estado, 'valor_nuevo' => $estado,
            'actor_id' => null, 'canal' => 'sistema', 'mensaje_texto' => $nota,
        ]);
    }

    private function registrarEjecucion(string $estado, array $resumen): void
    {
        DB::table('core.tareas_ejecuciones')->insert(['tarea' => 'seguimiento', 'estado' => $estado,
            'terminada_en' => DB::raw('clock_timestamp()'), 'resumen' => json_encode($resumen)]);
    }
}
