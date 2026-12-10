<?php

namespace App\Dominio\Mantenimiento;

use App\Dominio\Entrada\ServicioEntrada;
use App\Dominio\Llegadas\ServicioLlegadas;
use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Operaciones\ServicioOperaciones;
use App\Dominio\Parametros\ServicioParametros;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tarea de mantenimiento (ADR-021). n8n la llama cada 5 min:
 * - En cada corrida: cierra las conversaciones vencidas y avisa a la persona (RN-4.2), expira lo que dependía de ellas
 *   y pasa a «error» los mensajes que quedaron sin terminar de procesarse (con una alerta agrupada).
 * - Una vez al día, desde mantenimiento.hora (Lima): purgas de retención (Ley 29733) y el corte para que n8n borre
 *   los mensajes guardados por Evolution (en su propia BD, a la que el backend no tiene acceso).
 * Idempotente y con candado: dos corridas simultáneas no se pisan; la parte diaria corre una sola vez por fecha.
 */
class ServicioMantenimiento
{
    private const CANDADO = 731_004;

    /** Estados finales de la cola que se pueden purgar (los pendientes nunca se borran). */
    private const COLA_CERRADOS = ['enviado', 'simulado', 'fallido', 'cancelado'];

    /** Fotos borradas como máximo por día: acota la corrida; lo que quede se borra al día siguiente. */
    private const MAX_FOTOS = 2000;

    public function __construct(
        private readonly ServicioParametros $parametros,
        private readonly ServicioNotificaciones $notificaciones,
        private readonly ServicioOperaciones $operaciones,
        private readonly ServicioLlegadas $llegadas,
    ) {}

    /** @return array{estado:string, motivo?:string, resumen?:array<string,mixed>, evolution?:array{corte:string, corte_epoch:int}} */
    public function ejecutar(): array
    {
        if (! (bool) $this->parametros->valor('automatizacion.mantenimiento.activa')) {
            return ['estado' => 'omitida', 'motivo' => 'automatizacion_desactivada'];
        }
        if (! DB::selectOne('SELECT pg_try_advisory_lock(?) AS ok', [self::CANDADO])->ok) {
            return ['estado' => 'omitida', 'motivo' => 'otra_ejecucion_en_curso'];
        }
        $ejecucion = null;
        try {
            $ahora = CarbonImmutable::now('America/Lima');
            $fecha = $ahora->toDateString();
            $diaria = $this->tocaDiaria($ahora, $fecha);
            $ejecucion = (int) DB::table('core.tareas_ejecuciones')->insertGetId(['tarea' => 'mantenimiento', 'estado' => 'en_curso']);

            $resumen = ['conversaciones_vencidas' => $this->cerrarConversaciones(),
                'atascados' => $this->marcarAtascados()];
            $respuesta = ['estado' => 'ok'];
            if ($diaria) {
                $resumen += ['fecha_purga' => $fecha] + $this->purgar();
                // n8n borra en la BD de Evolution los mensajes anteriores a este instante (messageTimestamp es epoch)
                $corte = CarbonImmutable::now('UTC')->subDays((int) $this->parametros->valor('retencion.evolution_dias'));
                $respuesta['evolution'] = ['corte' => $corte->format('Y-m-d\TH:i:s\Z'), 'corte_epoch' => $corte->getTimestamp()];
            }
            DB::table('core.tareas_ejecuciones')->where('id', $ejecucion)->update([
                'estado' => 'ok', 'terminada_en' => DB::raw('clock_timestamp()'), 'resumen' => json_encode($resumen)]);

            return $respuesta + ['resumen' => $resumen];
        } catch (\Throwable $e) {
            if ($ejecucion !== null) {
                DB::table('core.tareas_ejecuciones')->where('id', $ejecucion)->update([
                    'estado' => 'error', 'terminada_en' => DB::raw('clock_timestamp()'),
                    'resumen' => json_encode(['error' => $e::class])]);   // sin el mensaje: puede llevar datos
            }
            throw $e;
        } finally {
            DB::select('SELECT pg_advisory_unlock(?)', [self::CANDADO]);
        }
    }

    private function tocaDiaria(CarbonImmutable $ahora, string $fecha): bool
    {
        [$h, $m] = array_map('intval', explode(':', (string) $this->parametros->valor('mantenimiento.hora')) + [1 => 0]);
        if ($ahora->lessThan($ahora->setTime($h, $m))) {
            return false;
        }

        return ! DB::table('core.tareas_ejecuciones')->where('tarea', 'mantenimiento')->where('estado', 'ok')
            ->whereRaw("resumen->>'fecha_purga' = ?", [$fecha])->exists();
    }

    /**
     * RN-4.2: conversaciones abiertas vencidas → expirada, aviso a la persona, cierre del mensaje que la abrió y
     * liberación de lo que esperaban. Cada una en su transacción: si algo falla, queda abierta para la corrida siguiente.
     */
    private function cerrarConversaciones(): int
    {
        $ids = DB::table('core.conversaciones')->where('estado', 'abierta')->where('expira_en', '<', $this->hace())
            ->orderBy('id')->limit(500)->pluck('id');
        $cerradas = 0;
        foreach ($ids as $id) {
            try {
                $cerradas += DB::transaction(fn () => $this->cerrarConversacion((int) $id));
            } catch (\Throwable $e) {
                // una conversación con problemas no detiene a las demás; se reintenta en la corrida siguiente
                DB::table('core.error_log')->insert(['origen' => 'backend', 'detalle_origen' => 'mantenimiento',
                    'error' => 'No se pudo cerrar una conversación vencida: '.$e::class,
                    'detalle' => json_encode(['conversacion_id' => (int) $id])]);
            }
        }

        return $cerradas;
    }

    private function cerrarConversacion(int $id): int
    {
        $c = DB::selectOne(<<<'SQL'
            UPDATE core.conversaciones SET estado = 'expirada'
             WHERE id = ? AND estado = 'abierta' AND expira_en < ?::timestamptz
             RETURNING id, persona_id, mensaje_id
            SQL, [$id, $this->hace()]);
        if ($c === null) {
            return 0;   // la persona respondió o la cerró otra corrida
        }
        ServicioEntrada::cerrarOrigen((int) $c->mensaje_id, 'expirada');
        $identidad = DB::table('core.inbound_messages as m')
            ->join('iam.identidades as i', function ($j) {
                $j->on('i.canal', '=', 'm.canal')->on('i.identificador', '=', 'm.remitente_id');
            })
            ->where('m.id', $c->mensaje_id)->value('i.id');
        $this->notificaciones->alActor('operacion.resultado', (int) $c->persona_id, $identidad === null ? null : (int) $identidad,
            "conversacion:{$c->id}:expirada", [
                'resultado' => 'Tu respuesta no llegó a tiempo y la pregunta anterior venció. Si aún hace falta, envía el mensaje completo de nuevo.',
                'codigo_viaje' => '',
            ]);
        $this->operaciones->expirarPendientes((int) $c->persona_id);
        $this->llegadas->liberarElecciones((int) $c->persona_id);

        return 1;
    }

    /** Mensajes en recibido/procesando hace más de mantenimiento.atascado_min → error, con una alerta agrupada. */
    private function marcarAtascados(): int
    {
        $min = (int) $this->parametros->valor('mantenimiento.atascado_min');
        $ids = array_map(fn ($f) => (int) $f->id, DB::select(<<<'SQL'
            UPDATE core.inbound_messages
               SET estado = 'error', resultado = coalesce(resultado, '{}'::jsonb) || '{"motivo": "atascado"}'::jsonb
             WHERE estado IN ('recibido', 'procesando') AND recibido_en < ?::timestamptz
             RETURNING id
            SQL, [$this->hace(minutos: $min)]));
        if ($ids !== []) {
            DB::table('core.error_log')->insert(['origen' => 'backend', 'detalle_origen' => 'mantenimiento',
                'error' => count($ids).' mensaje(s) recibido(s) no terminaron de procesarse y pasaron a error.',
                'detalle' => json_encode(['mensajes' => array_slice($ids, 0, 50)])]);
            // una alerta por hora como máximo, aunque cada corrida encuentre un lote nuevo
            $hora = CarbonImmutable::now('America/Lima')->format('Y-m-d\TH');
            $this->notificaciones->difundir('sistema.alerta', null, "mantenimiento:atascados:{$hora}", [
                'titulo' => 'Mensajes sin procesar',
                'detalle' => count($ids)." mensaje(s) quedaron sin procesar más de {$min} min. Revísalos en Mensajes recibidos (estado error).",
            ]);
        }

        return count($ids);
    }

    /** @return array<string,int> filas purgadas por tipo */
    private function purgar(): array
    {
        $dias = fn (string $clave) => $this->hace(dias: (int) $this->parametros->valor($clave));
        $registros = $dias('retencion.registros_dias');

        return [
            // el mensaje se conserva (texto, estado, resultado); solo se borra el payload del proveedor
            'payload_crudo' => DB::update('UPDATE core.inbound_messages SET payload_crudo = NULL
                WHERE payload_crudo IS NOT NULL AND recibido_en < ?::timestamptz', [$dias('retencion.mensajes_crudos_dias')]),
            'cola' => DB::table('notif.mensajes_salida')->whereIn('estado', self::COLA_CERRADOS)
                ->where('created_at', '<', $dias('retencion.cola_dias'))->delete(),
            // pasado el plazo (meses) ninguna llamada sigue en curso: se purgan en cualquier estado
            'ia_llamadas' => DB::table('ia.llamadas')
                ->where('created_at', '<', $this->hace(meses: (int) $this->parametros->valor('retencion.ia_llamadas_meses')))->delete(),
            'errores' => DB::table('core.error_log')->where('created_at', '<', $registros)->delete(),
            'ejecuciones' => DB::table('core.tareas_ejecuciones')
                ->where('iniciada_en', '<', $registros)->delete(),
            'fotos' => $this->purgarFotos(),
        ];
    }

    /**
     * ADR-023: borra del volumen media las fotos con más de retencion.fotos_meses y marca la evidencia
     * (archivo_purgado_en); la fila se conserva como traza. Nunca marca como purgada una foto que pueda seguir en disco
     * (A1/M2, QA ADR-023): sin evidencias/ en MEDIA_ROOT (volumen sin montar o ruta equivocada) no se toca nada, y una
     * foto ausente solo se marca si su carpeta AAAA/MM existe y se puede leer. Las tardías o sin asignar purgadas salen
     * de la bandeja (pasan a descartada): ya nadie puede revisarlas.
     */
    private function purgarFotos(): int
    {
        $corte = $this->hace(meses: (int) $this->parametros->valor('retencion.fotos_meses'));
        $filas = DB::table('transporte.evidencias')->whereNull('archivo_purgado_en')->where('recibida_en', '<', $corte)
            ->orderBy('recibida_en')->limit(self::MAX_FOTOS)->get(['id', 'archivo_ruta']);
        if ($filas->isEmpty()) {
            return 0;
        }
        $raiz = (string) config('plataforma.media_root');
        $base = $raiz === '' ? false : realpath($raiz);
        if ($base === false || ! is_dir($base.DIRECTORY_SEPARATOR.'evidencias')) {
            $this->errorFotos('La carpeta de fotos (MEDIA_ROOT/evidencias) no existe: no se purgó ninguna foto. Revisa el volumen media.',
                $filas->count());

            return 0;
        }

        $purgadas = 0;
        $fallidas = [];
        $carpetas = [];
        foreach ($filas as $f) {
            $estado = $this->borrarFoto($base, (string) $f->archivo_ruta);
            if ($estado === null) {
                $fallidas[] = $f->id;

                continue;
            }
            $marcada = DB::table('transporte.evidencias')->where('id', $f->id)->whereNull('archivo_purgado_en')
                ->update(['archivo_purgado_en' => DB::raw('now()')]);
            DB::table('transporte.evidencias')->where('id', $f->id)->whereIn('estado', ['sin_asignar', 'tardia'])
                ->update(['estado' => 'descartada', 'nota' => 'Foto eliminada por retención sin haberse asignado']);
            $purgadas += $marcada;
            $carpetas[$estado] = true;
        }
        // las carpetas vacías se quitan al final, después de marcar: otra evidencia del mismo mes cuyo archivo ya
        // faltaba se puede comprobar, y si la corrida se corta antes, la carpeta sigue para el día siguiente
        foreach (array_keys($carpetas) as $c) {
            $this->quitarCarpetasVacias($c, $base);
        }
        if ($fallidas !== []) {
            $this->errorFotos(count($fallidas).' foto(s) no se pudieron borrar o comprobar; se reintentará mañana.',
                count($fallidas), array_slice($fallidas, 0, 50));
        }

        return $purgadas;
    }

    /**
     * Borra una foto. Devuelve la carpeta que la contenía si ya no está en disco (borrada ahora o ausente con su carpeta
     * accesible), o null si no se pudo borrar o comprobar (queda para el día siguiente).
     */
    private function borrarFoto(string $base, string $relativa): ?string
    {
        // solo rutas como las que escribe ServicioLlegadas: evidencias/AAAA/MM/<archivo>, sin «..» ni enlaces
        if (preg_match('#^evidencias/\d{4}/\d{2}/[A-Za-z0-9_.-]+$#', $relativa) !== 1 || str_contains($relativa, '..')) {
            return null;
        }
        $ruta = $base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativa);
        $carpeta = dirname($ruta);
        if (! is_dir($carpeta) || is_link($carpeta) || ! is_readable($carpeta) || realpath($carpeta) !== $carpeta) {
            return null;   // carpeta ausente, inaccesible o que sale del volumen: no se puede afirmar que no esté
        }
        if (is_link($ruta)) {
            return null;
        }
        if (! file_exists($ruta)) {
            return $carpeta;   // ya no estaba
        }

        return is_file($ruta) && @unlink($ruta) ? $carpeta : null;
    }

    private function avisarFotos(string $detalle): void
    {
        $this->notificaciones->difundir('sistema.alerta', null,
            'mantenimiento:fotos:'.CarbonImmutable::now('America/Lima')->toDateString(),
            ['titulo' => 'Retención de fotos incompleta', 'detalle' => $detalle]);
    }

    /** Quita las carpetas AAAA/MM que quedaron vacías, sin salir nunca del volumen. */
    private function quitarCarpetasVacias(string $carpeta, string $base): void
    {
        for ($i = 0; $i < 2 && str_starts_with($carpeta, $base.DIRECTORY_SEPARATOR); $i++) {
            if (! @rmdir($carpeta)) {   // falla si no está vacía: se deja
                return;
            }
            $carpeta = dirname($carpeta);
        }
    }

    private function errorFotos(string $texto, int $cantidad, array $ids = []): void
    {
        DB::table('core.error_log')->insert(['origen' => 'backend', 'detalle_origen' => 'mantenimiento.fotos', 'error' => $texto,
            'detalle' => json_encode(['cantidad' => $cantidad, 'evidencias' => $ids])]);
        $this->avisarFotos($texto);   // B7: que no se incumpla la retención sin que nadie lo note
    }

    /** Instante ISO 8601 del reloj de la aplicación (el mismo que usan las demás reglas), menos lo indicado. */
    private function hace(int $minutos = 0, int $dias = 0, int $meses = 0): string
    {
        return CarbonImmutable::now('America/Lima')->subMonthsNoOverflow($meses)->subDays($dias)->subMinutes($minutos)
            ->toIso8601String();
    }
}
