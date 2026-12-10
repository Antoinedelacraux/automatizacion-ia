<?php

namespace App\Dominio\Llegadas;

use App\Dominio\Auditoria\Auditor;
use App\Dominio\DatosInvalidos;
use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Operaciones\ResolutorViaje;
use App\Dominio\Operaciones\ServicioOperaciones;
use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Permisos\EvaluadorPermisos;
use App\Dominio\Viajes\DatosViaje;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Llegadas con fotos (RN-5, ADR-008) y regularización (RN-7). Ninguna foto pasa por la IA (CA-L10): la validez se
 * decide por reglas (remitente = conductor vinculado, viaje abierto, foto posterior a la salida).
 *
 * Flujo: ServicioEntrada recibe el mensaje con imagen → `alRecibirImagen` pide a n8n descargar el medio (C3
 * `descargar_medio`) → n8n sube el archivo a POST /interno/evidencias → `guardar` lo valida, lo guarda fuera de la
 * carpeta pública y lo asocia.
 */
class ServicioLlegadas
{
    public const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const MAX_OPCIONES = 5;

    public function __construct(
        private readonly ServicioParametros $parametros,
        private readonly EvaluadorPermisos $permisos,
        private readonly ServicioNotificaciones $notificaciones,
        private readonly Auditor $auditor,
        private readonly ServicioOperaciones $operaciones,
    ) {}

    /** Conductor activo vinculado a la persona, o null (RN-5.1, RN-5.9). */
    public function conductorDe(int $personaId): ?object
    {
        return DB::table('transporte.conductores')->where('persona_id', $personaId)->where('activo', true)->first();
    }

    /**
     * Imagen recibida (C2 tipo «imagen»): si el remitente es un conductor con `llegada.registrar`, se pide el medio.
     *
     * @return array{0:string, 1:string, 2:?array} [estado del mensaje, motivo, medio para C3 o null]
     */
    public function alRecibirImagen(object $msg, int $personaId): array
    {
        $conductor = $this->conductorDe($personaId);
        $puede = $conductor !== null && DB::table('transporte.fundos')->pluck('id')
            ->contains(fn ($f) => $this->permisos->puede($personaId, 'llegada.registrar', (int) $f));
        if (! $puede) {
            return ['ignorado', 'no_conductor', null];   // CA-L07: se registra, no es llegada
        }

        return ['procesando', 'descargar_medio', ['provider_message_id' => $msg->provider_message_id]];
    }

    /**
     * Evidencia subida por n8n (contrato C8). Idempotente por mensaje y por SHA-256 (CA-L05).
     *
     * @return array{estado:string}&array
     */
    public function guardar(int $inboundId, string $mime, string $contenido): array
    {
        $existente = DB::table('transporte.evidencias')->where('inbound_message_id', $inboundId)->first();
        if ($existente !== null) {
            return $this->respuesta($existente);   // reintento de n8n
        }
        $msg = DB::table('core.inbound_messages')->where('id', $inboundId)->first();
        if ($msg === null || $msg->tipo !== 'imagen' || $msg->persona_id === null || $msg->estado !== 'procesando') {
            return ['estado' => 'rechazada', 'motivo' => 'mensaje_no_valido'];
        }
        $real = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contenido);
        $max = (int) config('plataforma.media_max_mb', 10) * 1024 * 1024;
        if (! isset(self::MIMES[$real]) || $real !== $mime || strlen($contenido) === 0 || strlen($contenido) > $max) {
            $this->cerrarMensaje($inboundId, 'error', ['motivo' => 'archivo_no_valido', 'mime' => $real]);

            return ['estado' => 'rechazada', 'motivo' => 'archivo_no_valido'];
        }
        $sha = hash('sha256', $contenido);
        if (DB::table('transporte.evidencias')->where('sha256', $sha)->exists()) {
            $this->cerrarMensaje($inboundId, 'duplicado', ['motivo' => 'misma_foto']);   // CA-L05

            return ['estado' => 'duplicada'];
        }

        // fuera de la carpeta pública (CA-L08); nombre aleatorio, nunca el del usuario
        $ahora = CarbonImmutable::now('America/Lima');
        $ruta = 'evidencias/'.$ahora->format('Y/m').'/'.Str::uuid().'.'.self::MIMES[$real];
        $absoluta = rtrim((string) config('plataforma.media_root'), '/').'/'.$ruta;
        if (! is_dir(dirname($absoluta)) && ! mkdir(dirname($absoluta), 0750, true) && ! is_dir(dirname($absoluta))) {
            throw new \RuntimeException('No se pudo crear la carpeta de evidencias');
        }
        if (file_put_contents($absoluta, $contenido, LOCK_EX) !== strlen($contenido)) {
            throw new \RuntimeException('No se pudo guardar la evidencia');
        }

        try {
            return DB::transaction(fn () => $this->asociar($msg, $ruta, $real, strlen($contenido), $sha));
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            @unlink($absoluta);   // la misma foto o el mismo mensaje llegó a la vez por otro camino
            $e = DB::table('transporte.evidencias')->where('inbound_message_id', $inboundId)->first();
            if ($e === null) {   // B1 (QA 3.7): la misma foto con otro mensaje a la vez: este mensaje se cierra
                $this->cerrarMensaje($inboundId, 'duplicado', ['motivo' => 'misma_foto']);

                return ['estado' => 'duplicada'];
            }

            return $this->respuesta($e);
        } catch (\Throwable $e) {
            @unlink($absoluta);
            throw $e;
        }
    }

    private function asociar(object $msg, string $ruta, string $mime, int $bytes, string $sha): array
    {
        $personaId = (int) $msg->persona_id;
        $conductor = DB::table('transporte.conductores')->where('persona_id', $personaId)->where('activo', true)
            ->lockForUpdate()->first();
        $enviado = CarbonImmutable::parse($msg->enviado_en);
        $evidencia = [
            'persona_id' => $personaId, 'inbound_message_id' => $msg->id, 'archivo_ruta' => $ruta, 'mime' => $mime,
            'bytes' => $bytes, 'sha256' => $sha, 'recibida_en' => $this->recepcion($msg)->toIso8601String(),
        ];
        if ($conductor === null) {
            return $this->sinAsignar($msg, $evidencia, 'El remitente ya no es un conductor activo.');
        }

        // RN-4.1: con una elección de viaje pendiente, la foto se suma a la misma pregunta
        $conv = DB::table('core.conversaciones')->where('persona_id', $personaId)->where('estado', 'abierta')
            ->where('tipo', 'elegir_viaje_evidencia')->where('expira_en', '>', DB::raw('now()'))
            ->lockForUpdate()->first();
        if ($conv !== null) {
            $id = $this->insertar($evidencia + ['viaje_id' => null, 'estado' => 'pendiente_eleccion']);
            $ctx = json_decode($conv->contexto, true);
            $ctx['evidencias'][] = $id;
            DB::table('core.conversaciones')->where('id', $conv->id)->update(['contexto' => json_encode($ctx)]);
            $this->cerrarMensaje((int) $msg->id, 'esperando_respuesta', ['evidencia_id' => $id, 'motivo' => 'eleccion_pendiente']);

            return ['estado' => 'pendiente_eleccion', 'evidencia_id' => $id];
        }

        $candidatos = $this->candidatos((int) $conductor->id, $personaId, $enviado);

        // RN-5.7: fotos siguientes dentro de la ventana se suman a la misma llegada, sin cambiar la hora. Solo si el
        // conductor no tiene otro viaje en tránsito: esa foto puede ser la llegada del otro viaje (A1, QA 3.7).
        if ($candidatos === []) {
            $ventana = (int) $this->parametros->valor('seguimiento.fotos_adicionales_min');
            $anterior = DB::table('transporte.evidencias as e')->join('transporte.viajes as v', 'v.id', '=', 'e.viaje_id')
                ->where('e.persona_id', $personaId)->where('e.estado', 'asociada')->where('v.estado', 'LLEGADA_CONFIRMADA')
                ->where('v.conductor_id', $conductor->id)
                ->where('e.recibida_en', '>=', $this->recepcion($msg)->subMinutes($ventana)->toIso8601String())
                ->orderByDesc('e.recibida_en')->first(['e.viaje_id']);
            if ($anterior !== null) {
                $id = $this->insertar($evidencia + ['viaje_id' => $anterior->viaje_id, 'estado' => 'asociada',
                    'asociada_en' => CarbonImmutable::now()->toIso8601String(), 'nota' => 'Foto adicional de la misma llegada']);
                $this->cerrarMensaje((int) $msg->id, 'procesado', ['evidencia_id' => $id, 'motivo' => 'foto_adicional']);

                return $this->respuesta(DB::table('transporte.evidencias')->where('id', $id)->first());
            }
        }

        if (count($candidatos) === 1) {
            $id = $this->insertar($evidencia + ['viaje_id' => null, 'estado' => 'pendiente_eleccion']);

            return $this->confirmarLlegada($candidatos[0]->id, $id, $msg, null);
        }
        if (count($candidatos) > 1) {   // RN-5.4 / CA-L02
            $id = $this->insertar($evidencia + ['viaje_id' => null, 'estado' => 'pendiente_eleccion']);
            $opciones = [];
            foreach (array_slice($candidatos, 0, self::MAX_OPCIONES) as $n => $v) {
                $d = DatosViaje::de($v->id);
                $opciones[] = ['numero' => $n + 1, 'viaje_id' => $v->id,
                    'texto' => "{$d['placa']} → {$d['destino']} · salida {$d['fecha_salida']} {$d['hora_salida']} ({$v->codigo})"];
            }
            // RN-4.1: una sola conversación abierta. Si había algo pendiente (p. ej. una corrección por confirmar),
            // queda sin efecto y se le dice al conductor (M2, QA 3.7)
            $habia = DB::table('core.conversaciones')->where('persona_id', $personaId)->where('estado', 'abierta')->exists();
            $this->operaciones->descartarAbiertas($personaId);
            DB::table('core.conversaciones')->where('persona_id', $personaId)->where('estado', 'abierta')->update(['estado' => 'cancelada']);
            $pregunta = ($habia ? 'Dejé sin efecto lo que tenías pendiente (vuelve a enviarlo si aún lo necesitas). ' : '')
                .'¿A qué viaje corresponde la foto de llegada? Responde con el número.';
            DB::table('core.conversaciones')->insert([
                'persona_id' => $personaId, 'tipo' => 'elegir_viaje_evidencia', 'mensaje_id' => $msg->id,
                'contexto' => json_encode(['evidencias' => [$id], 'opciones' => $opciones], JSON_UNESCAPED_UNICODE),
                'pregunta' => $pregunta,
                'expira_en' => DB::raw('now() + make_interval(mins => '.(int) $this->parametros->valor('conversacion.ttl_min').')'),
            ]);
            $this->alActor($msg, 'conversacion.pregunta', ['pregunta' => $pregunta,
                'opciones' => array_map(fn ($o) => ['numero' => $o['numero'], 'texto' => $o['texto']], $opciones)]);
            $this->cerrarMensaje((int) $msg->id, 'esperando_respuesta', ['evidencia_id' => $id, 'motivo' => 'elegir_viaje']);

            return ['estado' => 'pendiente_eleccion', 'evidencia_id' => $id];
        }

        // RN-5.5: sin candidatos y con un cierre automático reciente → evidencia tardía (nunca se asocia sola)
        $cerrado = DB::table('transporte.viajes')->where('conductor_id', $conductor->id)
            ->where('estado', 'CERRADO_AUTOMATICAMENTE')->where('fecha_salida', '<', $enviado->toIso8601String())
            ->orderByDesc('cerrado_en')->first();
        if ($cerrado !== null) {
            $horas = (int) $this->parametros->valor('seguimiento.evidencia_tardia_h', (int) $cerrado->fundo_id);
            if (CarbonImmutable::parse($cerrado->cerrado_en)->addHours($horas)->greaterThanOrEqualTo($enviado)) {
                $id = $this->insertar($evidencia + ['viaje_id' => null, 'estado' => 'tardia',
                    'nota' => "Posterior al cierre automático de {$cerrado->codigo}"]);
                $this->alActor($msg, 'operacion.resultado', ['resultado' =>
                    "Recibí la foto, pero el viaje {$cerrado->codigo} ya se cerró sin llegada. Un responsable la revisará para regularizarlo.",
                    'codigo_viaje' => $cerrado->codigo]);
                $this->cerrarMensaje((int) $msg->id, 'procesado', ['evidencia_id' => $id, 'motivo' => 'tardia']);

                return ['estado' => 'tardia', 'evidencia_id' => $id];
            }
        }

        return $this->sinAsignar($msg, $evidencia, 'El conductor no tiene viajes en tránsito ni cierres recientes.');
    }

    /**
     * Respuesta a «¿a qué viaje corresponde la foto?» (conversación elegir_viaje_evidencia).
     *
     * @return array{0:string, 1:string}|null [estado, motivo] o null si el texto no es una opción
     */
    public function responderEleccion(object $msg, object $remitente, object $conv): ?array
    {
        $ctx = json_decode($conv->contexto, true);
        if (! preg_match('/^\s*(?:opci[oó]n\s*)?(\d{1,2})\s*[.)]?\s*$/iu', (string) $msg->texto, $m)) {
            return null;
        }
        $opcion = $ctx['opciones'][(int) $m[1] - 1] ?? null;
        if ($opcion === null) {
            $this->alActor($msg, 'conversacion.pregunta', ['pregunta' => $conv->pregunta,
                'opciones' => array_map(fn ($o) => ['numero' => $o['numero'], 'texto' => $o['texto']], $ctx['opciones'])]);

            return ['esperando_respuesta', 'opcion_invalida'];
        }
        DB::table('core.conversaciones')->where('id', $conv->id)->update(['estado' => 'resuelta']);
        $origen = DB::table('core.inbound_messages')->where('id', $conv->mensaje_id)->first();
        $primera = array_shift($ctx['evidencias']);
        $r = $this->confirmarLlegada($opcion['viaje_id'], $primera, $origen, $msg);
        if ($r['estado'] === 'asociada') {
            foreach ($ctx['evidencias'] as $e) {   // las demás fotos de la misma espera, sin cambiar la hora
                DB::table('transporte.evidencias')->where('id', $e)->where('estado', 'pendiente_eleccion')->update([
                    'viaje_id' => $opcion['viaje_id'], 'estado' => 'asociada',
                    'asociada_en' => CarbonImmutable::now()->toIso8601String(), 'nota' => 'Foto adicional de la misma llegada',
                ]);
            }
            DB::table('core.inbound_messages')->whereIn('id', DB::table('transporte.evidencias')
                ->whereIn('id', [$primera, ...$ctx['evidencias']])->pluck('inbound_message_id'))
                ->where('estado', 'esperando_respuesta')->update(['estado' => 'procesado']);
        }

        return ['procesado', $r['estado'] === 'asociada' ? 'llegada_confirmada' : ($r['motivo'] ?? $r['estado'])];
    }

    /**
     * Fotos que esperaban una elección de viaje cuya conversación ya no está abierta (vencida, cancelada por un
     * mensaje nuevo): quedan sin asignar para revisión en el panel. Sin persona: todas (tarea de seguimiento).
     */
    public function liberarElecciones(?int $personaId = null): int
    {
        $liberadas = DB::select(<<<'SQL'
            UPDATE transporte.evidencias e
               SET estado = 'sin_asignar', nota = 'Sin respuesta a la elección de viaje'
             WHERE e.estado = 'pendiente_eleccion' AND (?::bigint IS NULL OR e.persona_id = ?::bigint)
               AND NOT EXISTS (SELECT 1 FROM core.conversaciones c
                                WHERE c.persona_id = e.persona_id AND c.tipo = 'elegir_viaje_evidencia'
                                  AND c.estado = 'abierta' AND c.expira_en > now()
                                  AND c.contexto->'evidencias' @> jsonb_build_array(e.id::text))
            RETURNING e.inbound_message_id
            SQL, [$personaId, $personaId]);
        if ($liberadas !== []) {   // B3 (QA 3.7): sus mensajes no quedan esperando para siempre
            DB::table('core.inbound_messages')->whereIn('id', array_map(fn ($r) => $r->inbound_message_id, $liberadas))
                ->where('estado', 'esperando_respuesta')
                ->update(['estado' => 'procesado', 'resultado' => json_encode(['motivo' => 'sin_respuesta_a_la_eleccion'])]);
        }

        return count($liberadas);
    }

    /**
     * M3 (QA 3.7): fotos cuya descarga nunca llegó (Evolution sin el medio, reintentos agotados en n8n). Pasados
     * 30 min el mensaje se cierra como error, se pide al conductor que la reenvíe y se avisa al administrador.
     */
    public function cerrarDescargasFallidas(): int
    {
        $fallidos = DB::select(<<<'SQL'
            UPDATE core.inbound_messages m
               SET estado = 'error', resultado = jsonb_build_object('motivo', 'descarga_fallida')
             WHERE m.tipo = 'imagen' AND m.estado = 'procesando' AND m.persona_id IS NOT NULL
               AND m.recibido_en < now() - interval '30 minutes'
               AND NOT EXISTS (SELECT 1 FROM transporte.evidencias e WHERE e.inbound_message_id = m.id)
            RETURNING m.*
            SQL);
        foreach ($fallidos as $m) {
            $this->alActor($m, 'operacion.resultado', ['resultado' =>
                'No pude recibir tu foto de llegada. Por favor, envíala de nuevo.', 'codigo_viaje' => '']);
        }
        if ($fallidos !== []) {
            $primero = min(array_map(fn ($m) => (int) $m->id, $fallidos));
            $this->notificaciones->difundir('sistema.alerta', null, "medios:descarga_fallida:{$primero}", [
                'titulo' => 'Fotos de llegada sin descargar',
                'detalle' => count($fallidos).' foto(s) no llegaron del proveedor de WhatsApp; se pidió reenviarlas. Revisa ap__medio_descargar.',
            ]);
        }

        return count($fallidos);
    }

    /** M7 (QA 3.7): descarta una foto sin asignar o tardía (no es de llegada, duplicada, ilegible). */
    public function descartar(string $evidenciaId, string $motivo, int $actorId, ?string $ip = null): void
    {
        DB::transaction(function () use ($evidenciaId, $motivo, $actorId, $ip) {
            if (! $this->permisos->puede($actorId, 'evidencia.asignar')) {
                throw new DatosInvalidos(['' => 'No tienes permiso para gestionar fotos sin asignar.']);
            }
            $motivo = trim($motivo);
            if (mb_strlen($motivo) < 5) {
                throw new DatosInvalidos(['motivo' => 'Escribe el motivo.']);
            }
            $e = DB::table('transporte.evidencias')->where('id', $evidenciaId)->lockForUpdate()->first();
            if ($e === null || ! in_array($e->estado, ['sin_asignar', 'tardia'], true)) {
                throw new DatosInvalidos(['' => 'Solo se descartan fotos sin asignar o tardías.']);
            }
            DB::table('transporte.evidencias')->where('id', $evidenciaId)->update([
                'estado' => 'descartada', 'asociada_por' => $actorId, 'nota' => 'Descartada: '.mb_substr($motivo, 0, 200)]);
            $this->auditor->registrar('evidencia.descartar', 'evidencia', $evidenciaId, ['estado' => $e->estado],
                ['estado' => 'descartada', 'motivo' => $motivo], $actorId, 'panel', $ip);
        });
    }

    /**
     * RN-5.3: asocia la evidencia y confirma la llegada con la hora de ENVÍO de la foto. Si el viaje ya no admite
     * llegada (lo cerró la tarea o una corrección mientras se elegía), la foto queda sin asignar.
     */
    private function confirmarLlegada(string $viajeId, string $evidenciaId, object $msgFoto, ?object $msgRespuesta): array
    {
        $viaje = DB::table('transporte.viajes')->where('id', $viajeId)->lockForUpdate()->first();
        $enviado = CarbonImmutable::parse($msgFoto->enviado_en);
        // M1 (QA 3.7): mientras se elegía pudo cambiar el conductor del viaje o su fundo
        $personaFoto = (int) $msgFoto->persona_id;
        $esSuyo = (int) $viaje->conductor_id === (int) DB::table('transporte.conductores')->where('persona_id', $personaFoto)
            ->where('activo', true)->value('id')
            && $this->permisos->puede($personaFoto, 'llegada.registrar', (int) $viaje->fundo_id);
        if (! $esSuyo || ! in_array($viaje->estado, ResolutorViaje::ABIERTOS, true)
            || CarbonImmutable::parse($viaje->fecha_salida)->greaterThanOrEqualTo($enviado)) {
            DB::table('transporte.evidencias')->where('id', $evidenciaId)->update(['estado' => 'sin_asignar',
                'nota' => "El viaje {$viaje->codigo} ya no admitía la llegada"]);
            $this->alActor($msgRespuesta ?? $msgFoto, 'operacion.resultado', ['resultado' =>
                "El viaje {$viaje->codigo} ya no está en tránsito; dejé la foto para revisión de un responsable.", 'codigo_viaje' => $viaje->codigo]);
            $this->cerrarMensaje((int) $msgFoto->id, 'procesado', ['evidencia_id' => $evidenciaId, 'motivo' => 'viaje_no_admite']);

            return ['estado' => 'sin_asignar', 'evidencia_id' => $evidenciaId, 'motivo' => 'viaje_no_admite'];
        }

        // RN-5.3: hora de envío; B5 (QA 3.7): un envío posterior a la recepción (reloj adelantado) no puede dejar la
        // llegada en el futuro: se usa la recepción y la hora queda como no confiable
        $recepcion = $this->recepcion($msgFoto);
        $adelantado = $enviado->greaterThan($recepcion);
        $enviado = $adelantado ? $recepcion : $enviado;
        $desfase = abs($recepcion->diffInMinutes($enviado));
        $confiable = ! $adelantado && $desfase <= (int) $this->parametros->valor('llegada.desfase_max_min');
        $ahora = CarbonImmutable::now()->toIso8601String();
        DB::table('transporte.viajes')->where('id', $viajeId)->update([
            'estado' => 'LLEGADA_CONFIRMADA', 'llegada_en' => $enviado->toIso8601String(), 'llegada_fuente' => 'foto',
            'llegada_confiable' => $confiable, 'cierre_motivo' => 'llegada', 'cerrado_en' => $ahora,
            'proximo_seguimiento_en' => null,
        ]);
        DB::table('transporte.evidencias')->where('id', $evidenciaId)->update([
            'viaje_id' => $viajeId, 'estado' => 'asociada', 'asociada_en' => $ahora,
            'asociada_por' => null,
        ]);
        $nuevo = DB::table('transporte.viajes')->where('id', $viajeId)->first();
        DB::table('transporte.viaje_historial')->insert([
            'viaje_id' => $viajeId, 'version' => $nuevo->version, 'accion' => 'LLEGADA', 'campo' => 'estado',
            'valor_anterior' => $viaje->estado, 'valor_nuevo' => 'LLEGADA_CONFIRMADA', 'actor_id' => $msgFoto->persona_id,
            'canal' => 'whatsapp', 'mensaje_id' => $msgFoto->id,
            'mensaje_texto' => 'Foto de llegada'.($confiable ? '' : ' (hora no confiable: recepción con retraso)'),
        ]);

        $datos = self::datosLlegada($viajeId);
        $n = (int) $this->notificaciones->alActor('llegada.acuse', (int) $msgFoto->persona_id, null, "viaje:{$viajeId}:llegada",
            $datos + ['resultado' => 'Llegada registrada'], $viajeId);
        $n += $this->notificaciones->difundir('viaje.llegada', (int) $viaje->fundo_id, "viaje:{$viajeId}:llegada", $datos,
            $viajeId, (int) $msgFoto->persona_id);
        $this->cerrarMensaje((int) $msgFoto->id, 'procesado', ['evidencia_id' => $evidenciaId, 'motivo' => 'llegada_confirmada']);

        return ['estado' => 'asociada', 'evidencia_id' => $evidenciaId, 'viaje' => ['codigo' => $viaje->codigo],
            'llegada_en' => $enviado->toIso8601String(), 'tiempo_traslado_min' => (int) $nuevo->tiempo_traslado_min,
            'llegada_confiable' => $confiable, 'mensajes_encolados' => $n];
    }

    /**
     * RN-7: regularización desde el panel de un viaje cerrado automáticamente.
     *
     * @param  ?string  $evidenciaId  evidencia tardía o sin asignar del conductor del viaje
     * @param  ?CarbonImmutable  $horaVerificada  hora de llegada comprobada por quien regulariza (la hace confiable)
     */
    public function regularizar(string $viajeId, ?string $evidenciaId, ?CarbonImmutable $horaVerificada, string $motivo,
                                int $actorId, ?string $ip = null): array
    {
        return DB::transaction(function () use ($viajeId, $evidenciaId, $horaVerificada, $motivo, $actorId, $ip) {
            $viaje = DB::table('transporte.viajes')->where('id', $viajeId)->lockForUpdate()->first();
            if ($viaje === null || ! $this->permisos->puede($actorId, 'viaje.regularizar', (int) $viaje->fundo_id)) {
                throw new DatosInvalidos(['' => 'No tienes permiso para regularizar este viaje.']);
            }
            if ($viaje->estado !== 'CERRADO_AUTOMATICAMENTE') {
                throw new DatosInvalidos(['' => 'Solo se regularizan viajes cerrados automáticamente.']);
            }
            $motivo = trim($motivo);
            if (mb_strlen($motivo) < 5) {
                throw new DatosInvalidos(['motivo' => 'Escribe el motivo de la regularización.']);
            }
            $evidencia = null;
            if ($evidenciaId !== null) {
                $evidencia = collect($this->evidenciasParaRegularizar($viaje))->firstWhere('id', $evidenciaId);
                if ($evidencia === null) {
                    throw new DatosInvalidos(['evidencia_id' => 'Esa evidencia no se puede usar para este viaje.']);
                }
            } elseif ($horaVerificada === null) {
                throw new DatosInvalidos(['hora' => 'Sin evidencia, indica la hora de llegada comprobada.']);
            }
            // RN-7.3: hora de envío de la foto; la hora comprobada la reemplaza y la vuelve confiable
            $llegada = $horaVerificada ?? CarbonImmutable::parse($evidencia->enviado_en);
            $confiable = $horaVerificada !== null && $evidencia !== null;
            $salida = CarbonImmutable::parse($viaje->fecha_salida);
            if ($llegada->lessThanOrEqualTo($salida) || $llegada->greaterThan(CarbonImmutable::now()->addMinutes(10))) {
                throw new DatosInvalidos(['hora' => 'La llegada debe ser posterior a la salida y no estar en el futuro.']);
            }

            $operacionId = (string) DB::table('transporte.operaciones')->insertGetId([
                'viaje_id' => $viajeId, 'intencion' => 'regularizar_llegada', 'estado' => 'aplicada',
                'plan' => json_encode(['evidencia_id' => $evidenciaId, 'llegada_en' => $llegada->toIso8601String(),
                    'confiable' => $confiable, 'motivo' => $motivo], JSON_UNESCAPED_UNICODE),
                'version_base' => $viaje->version, 'actor_id' => $actorId, 'canal' => 'panel', 'interpretado_por' => 'panel',
                'aplicada_en' => CarbonImmutable::now()->toIso8601String(),
            ], 'id');
            DB::table('transporte.viajes')->where('id', $viajeId)->update([
                'estado' => 'LLEGADA_CONFIRMADA', 'llegada_en' => $llegada->toIso8601String(), 'llegada_fuente' => 'regularizacion',
                'llegada_confiable' => $confiable, 'regularizado' => true, 'cierre_motivo' => 'llegada',
            ]);
            if ($evidencia !== null) {
                DB::table('transporte.evidencias')->where('id', $evidencia->id)->update([
                    'viaje_id' => $viajeId, 'estado' => 'asociada', 'asociada_por' => $actorId,
                    'asociada_en' => CarbonImmutable::now()->toIso8601String(), 'nota' => 'Regularización: '.mb_substr($motivo, 0, 200),
                ]);
            }
            $nuevo = DB::table('transporte.viajes')->where('id', $viajeId)->first();
            DB::table('transporte.viaje_historial')->insert([
                'viaje_id' => $viajeId, 'version' => $nuevo->version, 'operacion_id' => $operacionId, 'accion' => 'REGULARIZAR',
                'campo' => 'estado', 'valor_anterior' => 'CERRADO_AUTOMATICAMENTE', 'valor_nuevo' => 'LLEGADA_CONFIRMADA',
                'actor_id' => $actorId, 'canal' => 'panel', 'mensaje_texto' => 'Panel: '.mb_substr($motivo, 0, 300),
            ]);
            $this->auditor->registrar('viaje.regularizar', 'viaje', $viajeId, ['estado' => $viaje->estado],
                ['operacion_id' => $operacionId, 'evidencia_id' => $evidenciaId, 'llegada_en' => $llegada->toIso8601String(),
                    'confiable' => $confiable], $actorId, 'panel', $ip);
            $this->notificaciones->difundir('viaje.llegada', (int) $viaje->fundo_id, "viaje:{$viajeId}:llegada",
                self::datosLlegada($viajeId), $viajeId, $actorId);

            return ['estado' => 'regularizado', 'operacion_id' => $operacionId, 'llegada_confiable' => $confiable];
        });
    }

    /**
     * Evidencias que pueden regularizar el viaje (RN-7.2): tardías o sin asignar, enviadas por el conductor del viaje
     * después de la salida. Nunca de otras personas (datos de otros fundos).
     *
     * @return list<object>
     */
    public function evidenciasParaRegularizar(object $viaje): array
    {
        $personaConductor = DB::table('transporte.conductores')->where('id', $viaje->conductor_id)->value('persona_id');
        if ($personaConductor === null || $viaje->estado !== 'CERRADO_AUTOMATICAMENTE' || $viaje->cerrado_en === null) {
            return [];
        }
        // M5 (QA 3.7): solo fotos de la ventana de evidencia tardía y anteriores al siguiente viaje del conductor
        $horas = (int) $this->parametros->valor('seguimiento.evidencia_tardia_h', (int) $viaje->fundo_id);
        $limite = CarbonImmutable::parse($viaje->cerrado_en)->addHours($horas)->toIso8601String();
        $siguiente = DB::table('transporte.viajes')->where('conductor_id', $viaje->conductor_id)->where('id', '<>', $viaje->id)
            ->where('fecha_salida', '>', $viaje->fecha_salida)->where('estado', '<>', 'CANCELADO')->min('fecha_salida');

        return DB::table('transporte.evidencias as e')->join('core.inbound_messages as m', 'm.id', '=', 'e.inbound_message_id')
            ->where('e.persona_id', $personaConductor)->whereIn('e.estado', ['tardia', 'sin_asignar'])
            ->whereNull('e.archivo_purgado_en')   // M3 (QA ADR-023): sin foto no hay evidencia que mirar
            ->where('m.enviado_en', '>', $viaje->fecha_salida)->where('m.enviado_en', '<=', $limite)
            ->when($siguiente !== null, fn ($q) => $q->where('m.enviado_en', '<', $siguiente))->orderBy('m.enviado_en')
            ->get(['e.id', 'e.estado', 'e.recibida_en', 'm.enviado_en', 'e.archivo_ruta', 'e.mime'])->all();
    }

    /** ¿Puede el usuario ver la foto? Asociada: evidencia.ver sobre el fundo; si no, la del viaje que regulariza. */
    public function puedeVer(int $personaId, object $evidencia, ?object $viajeContexto = null): bool
    {
        if ($evidencia->viaje_id !== null) {
            $fundo = DB::table('transporte.viajes')->where('id', $evidencia->viaje_id)->value('fundo_id');

            return $this->permisos->puede($personaId, 'evidencia.ver', (int) $fundo);
        }
        // fotos sin viaje: quien gestiona las fotos sin asignar (alcance global) o quien regulariza un viaje candidato
        if ($viajeContexto === null && $this->permisos->puede($personaId, 'evidencia.asignar')) {
            return true;
        }
        if ($viajeContexto === null || ! $this->permisos->puede($personaId, 'viaje.regularizar', (int) $viajeContexto->fundo_id)) {
            return false;
        }

        return collect($this->evidenciasParaRegularizar($viajeContexto))->contains('id', $evidencia->id);
    }

    public static function datosLlegada(string $viajeId): array
    {
        $v = DB::table('transporte.viajes')->where('id', $viajeId)->first();
        $llegada = $v->llegada_en === null ? null : CarbonImmutable::parse($v->llegada_en)->setTimezone('America/Lima');
        $min = $v->tiempo_traslado_min === null ? null : (int) $v->tiempo_traslado_min;

        return DatosViaje::de($viajeId) + [
            'fecha_llegada' => $llegada?->format('d/m/Y') ?? '',
            'hora_llegada' => $llegada?->format('H:i') ?? '',
            'tiempo_traslado' => $min === null ? '' : intdiv($min, 60).':'.str_pad((string) ($min % 60), 2, '0', STR_PAD_LEFT),
            'cantidad_fotos' => (string) DB::table('transporte.evidencias')->where('viaje_id', $viajeId)->where('estado', 'asociada')->count(),
            'regularizado' => $v->regularizado ? 'Sí' : '',
        ];
    }

    // ------------------------------------------------------------------ internos

    /** @return list<object> RN-5.2: viajes abiertos del conductor con salida anterior a la foto */
    private function candidatos(int $conductorId, int $personaId, CarbonImmutable $enviado): array
    {
        return array_values(array_filter(
            DB::table('transporte.viajes')->where('conductor_id', $conductorId)->whereIn('estado', ResolutorViaje::ABIERTOS)
                ->where('fecha_salida', '<', $enviado->toIso8601String())->orderByDesc('fecha_salida')->lockForUpdate()->get()->all(),
            fn ($v) => $this->permisos->puede($personaId, 'llegada.registrar', (int) $v->fundo_id)));
    }

    /** RN-5.6: sin viaje ni cierre reciente → sin asignar y aviso al administrador. */
    private function sinAsignar(object $msg, array $evidencia, string $nota): array
    {
        $id = $this->insertar($evidencia + ['viaje_id' => null, 'estado' => 'sin_asignar', 'nota' => $nota]);
        $nombre = (string) DB::table('iam.personas')->where('id', $msg->persona_id)->value('nombre');
        $this->notificaciones->difundir('sistema.alerta', null, "evidencia:{$id}:sin_asignar",
            ['titulo' => 'Foto de llegada sin viaje', 'detalle' => "{$nombre} envió una foto que no corresponde a ningún viaje en tránsito. Revísala en el panel."]);
        $this->alActor($msg, 'operacion.resultado', ['resultado' =>
            'Recibí la foto, pero no encontré un viaje tuyo en tránsito. Un responsable la revisará.', 'codigo_viaje' => '']);
        $this->cerrarMensaje((int) $msg->id, 'procesado', ['evidencia_id' => $id, 'motivo' => 'sin_asignar']);

        return ['estado' => 'sin_asignar', 'evidencia_id' => $id];
    }

    private function insertar(array $fila): string
    {
        return (string) DB::table('transporte.evidencias')->insertGetId($fila, 'id');
    }

    /** Recepción = la más temprana entre la hora del sistema y la de registro del mensaje. */
    private function recepcion(object $msg): CarbonImmutable
    {
        $registro = CarbonImmutable::parse($msg->recibido_en);
        $ahora = CarbonImmutable::now();

        return $registro->lessThan($ahora) ? $registro : $ahora;
    }

    private function alActor(object $msg, string $tipo, array $datos): void
    {
        $identidad = DB::table('iam.identidades')->where('persona_id', $msg->persona_id)->where('canal', $msg->canal)
            ->where('activo', true)->where(fn ($q) => $q->where('identificador', $msg->remitente_id)
                ->orWhere('identificador', $msg->remitente_alt_id))->value('id');
        $this->notificaciones->alActor($tipo, (int) $msg->persona_id, $identidad === null ? null : (int) $identidad,
            "mensaje:{$msg->id}:{$tipo}", $datos);
    }

    private function cerrarMensaje(int $id, string $estado, array $resultado): void
    {
        DB::table('core.inbound_messages')->where('id', $id)->update([
            'estado' => $estado, 'intencion' => 'llegada', 'interpretado_por' => 'ninguno',
            'resultado' => json_encode($resultado, JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function respuesta(object $e): array
    {
        $r = ['estado' => $e->estado, 'evidencia_id' => $e->id];
        if ($e->viaje_id !== null) {
            $v = DB::table('transporte.viajes')->where('id', $e->viaje_id)->first(['codigo', 'llegada_en', 'tiempo_traslado_min']);
            $r += ['viaje' => ['codigo' => $v->codigo], 'llegada_en' => $v->llegada_en, 'tiempo_traslado_min' => $v->tiempo_traslado_min];
        }

        return $r;
    }
}
