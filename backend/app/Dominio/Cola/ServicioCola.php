<?php

namespace App\Dominio\Cola;

use App\Dominio\Auditoria\Auditor;
use App\Dominio\DatosInvalidos;
use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Parametros\ServicioParametros;
use Illuminate\Support\Facades\DB;

/**
 * Cola de salida en PostgreSQL (ADR-004, RN-8). n8n la vacía con /interno/salida/reclamar y devuelve cada resultado.
 *
 * Estados: pendiente → enviando → enviado | simulado
 *                                → reintentar (espera backoff) → enviando …
 *                                → fallido (final, con alerta)
 *          enviando con la reserva vencida → incierto (no se reenvía solo; se revisa en el panel)
 *          allowlist + destinatario que no es de prueba → cancelado
 */
class ServicioCola
{
    public const MODOS = ['dry_run', 'allowlist', 'live'];

    /** Estados que se pueden reintentar o cancelar a mano desde Mensajería (CA-M03). */
    public const REINTENTABLES = ['fallido', 'incierto'];   // un cancelado no revive (M2, QA 3.8)

    public const CANCELABLES = ['pendiente', 'reintentar', 'incierto'];

    public function __construct(
        private readonly ServicioParametros $parametros,
        private readonly Auditor $auditor,
        private readonly ServicioNotificaciones $notificaciones,
    ) {}

    public function modo(): string
    {
        $modo = (string) config('plataforma.whatsapp_mode');

        return in_array($modo, self::MODOS, true) ? $modo : 'dry_run';   // valor desconocido = el más seguro
    }

    /**
     * Reserva hasta $limite mensajes listos. Dos despachadores simultáneos nunca reciben el mismo mensaje
     * (FOR UPDATE SKIP LOCKED, CA-K05).
     *
     * @return array{modo:string, intervalo_ms:int, jitter_ms:int, mensajes:list<array<string,mixed>>}
     */
    public function reclamar(string $canal = 'whatsapp', ?int $limite = null): array
    {
        $modo = $this->modo();
        $limite = max(1, min($limite ?? (int) $this->parametros->valor('cola.lote'), 50));
        $bloqueoS = (int) $this->parametros->valor('cola.bloqueo_s');

        $this->marcarInciertos();
        $this->cancelarNoEntregables($canal, $modo);

        // Los filtros de destinatario se repiten en la propia reserva: un mensaje que cambie entre la cancelación y
        // la reserva nunca llega a n8n (allowlist y personas o números desactivados).
        $soloPrueba = $modo === 'allowlist';
        $filas = DB::select(
            "WITH listos AS (
                 SELECT m.id FROM notif.mensajes_salida m
                   JOIN iam.identidades i ON i.id = m.identidad_id AND i.activo AND i.es_destino
                   JOIN iam.personas p ON p.id = m.persona_id AND p.activo
                  WHERE m.estado IN ('pendiente', 'reintentar') AND m.canal = ?
                    AND m.programado_para <= now() AND m.proximo_intento <= now() AND m.intentos < m.max_intentos
                    AND (NOT ?::boolean OR (m.es_prueba AND p.es_prueba))
                  ORDER BY m.prioridad, m.proximo_intento, m.id
                  LIMIT ?
                  FOR UPDATE OF m SKIP LOCKED)
             UPDATE notif.mensajes_salida m
                SET estado = 'enviando', intentos = m.intentos + 1,
                    bloqueado_hasta = now() + make_interval(secs => ?)
               FROM listos, iam.identidades i
              WHERE m.id = listos.id AND i.id = m.identidad_id
          RETURNING m.id, m.canal, i.identificador AS destino, m.cuerpo, m.es_prueba, m.intentos, m.bloqueado_hasta",
            [$canal, $soloPrueba, $limite, $bloqueoS],
        );

        return [
            'modo' => $modo,
            // ritmo de envío para el despachador de n8n (parámetros editables en el panel)
            'intervalo_ms' => (int) $this->parametros->valor('cola.intervalo_ms'),
            'jitter_ms' => (int) $this->parametros->valor('cola.jitter_ms'),
            'mensajes' => array_map(fn ($f) => [
                'id' => (int) $f->id,
                'canal' => $f->canal,
                'destino' => $f->destino,
                'es_prueba' => (bool) $f->es_prueba,
                'cuerpo' => $f->cuerpo,
                'intento' => (int) $f->intentos,
                'bloqueado_hasta' => $f->bloqueado_hasta,
            ], $filas),
        ];
    }

    /**
     * Registra el resultado informado por n8n. Idempotente: un resultado repetido o tardío sobre un mensaje ya
     * cerrado no cambia nada. Se acepta sobre `incierto` porque aclara qué pasó.
     *
     * $intento es el número de intento que devolvió reclamar(): un resultado de un intento anterior no se aplica al
     * intento en curso.
     *
     * @param  string  $resultado  enviado | simulado | error_transitorio | error_permanente
     * @return array{aceptado:bool, estado:string}
     */
    public function registrarResultado(int $id, string $resultado, int $intento, ?string $providerMessageId = null, ?string $error = null): array
    {
        if (! in_array($resultado, ['enviado', 'simulado', 'error_transitorio', 'error_permanente'], true)) {
            throw new \InvalidArgumentException("Resultado desconocido: {$resultado}");
        }

        return DB::transaction(function () use ($id, $resultado, $intento, $providerMessageId, $error) {
            $m = DB::table('notif.mensajes_salida')->where('id', $id)->lockForUpdate()->first();
            if ($m === null) {
                throw new MensajeNoEncontrado("No existe el mensaje {$id}");
            }
            if (! in_array($m->estado, ['enviando', 'incierto'], true) || (int) $m->intentos !== $intento) {
                return ['aceptado' => false, 'estado' => $m->estado];
            }

            $error = $error === null ? null : mb_substr($error, 0, 1000);
            $base = ['bloqueado_hasta' => null];

            switch ($resultado) {
                case 'enviado':
                case 'simulado':
                    if ($resultado === 'enviado' && $this->modo() === 'dry_run') {
                        $this->alerta('cola.modo_inconsistente', $id, 'n8n informó un envío real con el backend en dry_run');
                    }
                    $cambios = $base + ['estado' => $resultado, 'enviado_en' => DB::raw('now()'),
                        'provider_message_id' => $providerMessageId, 'ultimo_error' => null];
                    break;

                case 'error_transitorio':
                    if ($m->intentos < $m->max_intentos) {
                        $espera = $this->esperaReintento((int) $m->intentos);
                        $cambios = $base + ['estado' => 'reintentar', 'ultimo_error' => $error,
                            'proximo_intento' => DB::raw('now() + make_interval(secs => '.(int) $espera.')')];
                        break;
                    }
                    // sin intentos restantes: fallido
                    // no break
                default:
                    $cambios = $base + ['estado' => 'fallido', 'ultimo_error' => $error];
                    $this->alerta('cola.fallido', $id, $error ?? 'Envío fallido', ['intentos' => (int) $m->intentos]);
            }

            DB::table('notif.mensajes_salida')->where('id', $id)->update($cambios);

            return ['aceptado' => true, 'estado' => $cambios['estado']];
        });
    }

    /** Segundos de espera antes del reintento que sigue al intento n.º $intentoActual (1, 2, 3 …). */
    public function esperaReintento(int $intentoActual): int
    {
        $esperas = array_values(array_filter((array) $this->parametros->valor('cola.backoff_s'),
            fn ($s) => is_int($s) && $s >= 1 && $s <= 86400));
        if ($esperas === []) {
            return 600;
        }

        return $esperas[min(max(0, $intentoActual - 1), count($esperas) - 1)];
    }

    /** Reservas vencidas sin resultado → incierto (CA-K09). Nunca vuelven a reclamarse solas. */
    private function marcarInciertos(): void
    {
        $ids = DB::select(
            "UPDATE notif.mensajes_salida
                SET estado = 'incierto', bloqueado_hasta = NULL,
                    ultimo_error = 'La reserva venció sin resultado: puede o no haberse enviado'
              WHERE estado = 'enviando' AND bloqueado_hasta < now()
          RETURNING id",
        );
        foreach ($ids as $f) {
            $this->alerta('cola.incierto', (int) $f->id, 'Reserva vencida sin resultado');
        }
    }

    /**
     * Cancela lo que no debe salir: destinatario o número desactivado (Ley 29733) y, en allowlist, todo lo que no
     * sea de prueba (RN-8.7).
     */
    protected function cancelarNoEntregables(string $canal, string $modo): void
    {
        DB::update(
            "UPDATE notif.mensajes_salida m
                SET estado = 'cancelado',
                    ultimo_error = CASE WHEN NOT (p.activo AND i.activo AND i.es_destino)
                                        THEN 'El destinatario o su número están desactivados'
                                        ELSE 'allowlist: el destinatario no es de prueba' END
               FROM iam.personas p, iam.identidades i
              WHERE p.id = m.persona_id AND i.id = m.identidad_id
                AND m.canal = ? AND m.estado IN ('pendiente', 'reintentar')
                AND (NOT (p.activo AND i.activo AND i.es_destino)
                     OR (?::boolean AND NOT (m.es_prueba AND p.es_prueba)))",
            [$canal, $modo === 'allowlist'],
        );
    }

    /**
     * Reintento manual (CA-M03) de un «fallido» o «incierto». Un «incierto» pudo haberse entregado: el panel lo advierte.
     * Los intentos NO vuelven a cero (M1, QA 3.8): el resultado tardío del envío anterior trae otro número de intento y
     * se rechaza; se amplía el tope. Los tipos con horario se reprograman dentro de él (RN-8.5). El modo de envío
     * (dry_run/allowlist) se sigue aplicando al reclamar.
     */
    public function reintentarManual(int $id, int $actorId, ?string $ip = null): void
    {
        $m = DB::table('notif.mensajes_salida as m')->join('notif.tipos as t', 't.codigo', '=', 'm.tipo_codigo')
            ->leftJoin('transporte.viajes as v', 'v.id', '=', 'm.viaje_id')->where('m.id', $id)
            ->first(['m.intentos', 't.respeta_horario', 'v.fundo_id']);
        $programado = $m !== null && $m->respeta_horario
            ? $this->notificaciones->dentroDeHorario($m->fundo_id === null ? null : (int) $m->fundo_id) : DB::raw('now()');
        $this->cambiarManual($id, self::REINTENTABLES, ['estado' => 'pendiente',
            'max_intentos' => DB::raw('intentos + '.max(1, (int) $this->parametros->valor('cola.max_intentos'))),
            'proximo_intento' => DB::raw('now()'), 'programado_para' => $programado, 'bloqueado_hasta' => null],
            'mensaje.reintentar', $actorId, $ip);
    }

    /** Cancelación manual (CA-M03). Un mensaje «enviando» no se cancela: lo tiene n8n y su resultado manda. */
    public function cancelarManual(int $id, int $actorId, ?string $ip = null): void
    {
        $this->cambiarManual($id, self::CANCELABLES, ['estado' => 'cancelado', 'bloqueado_hasta' => null],
            'mensaje.cancelar', $actorId, $ip);
    }

    private function cambiarManual(int $id, array $desde, array $cambios, string $accion, int $actorId, ?string $ip): void
    {
        DB::transaction(function () use ($id, $desde, $cambios, $accion, $actorId, $ip) {
            $m = DB::table('notif.mensajes_salida')->where('id', $id)->lockForUpdate()->first();
            if ($m === null) {
                throw new MensajeNoEncontrado("No existe el mensaje {$id}");
            }
            if (! in_array($m->estado, $desde, true)) {
                throw new DatosInvalidos(['' => "El mensaje está «{$m->estado}»; ya no admite esta acción."]);
            }
            DB::table('notif.mensajes_salida')->where('id', $id)->update($cambios);
            $this->auditor->registrar($accion, 'mensaje_salida', (string) $id,
                ['estado' => $m->estado, 'intentos' => (int) $m->intentos],
                ['estado' => $cambios['estado']], $actorId, 'panel', $ip);
        });
    }

    /**
     * Alerta operativa. En esta fase queda en core.error_log (visible en el monitor); el aviso por WhatsApp a los
     * suscritos a sistema.alerta se agrega con las suscripciones (fase 3.4).
     */
    private function alerta(string $tipo, int $mensajeId, string $texto, array $detalle = []): void
    {
        DB::table('core.error_log')->insert([
            'origen' => 'backend.cola',
            'detalle_origen' => $tipo,
            'error' => $texto,
            'detalle' => json_encode(['mensaje_salida_id' => $mensajeId] + $detalle, JSON_UNESCAPED_UNICODE),
        ]);
    }
}
