<?php

namespace App\Dominio\Entrada;

use App\Dominio\Interpretacion\ParserOperaciones;
use App\Dominio\Interpretacion\ParserSalida;
use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Operaciones\ResolutorViaje;
use App\Dominio\Operaciones\ServicioOperaciones;
use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Permisos\EvaluadorPermisos;
use App\Dominio\Texto\Normalizador;
use App\Dominio\Viajes\DatosViaje;
use Illuminate\Support\Facades\DB;

/**
 * Correcciones y cancelaciones por WhatsApp (RN-3, RN-4): resolución del viaje, preguntas, confirmación y resultado.
 * Las conversaciones guardan el borrador compacto (operaciones + respuestas), nunca un historial (RN-4.4). Las
 * respuestas se resuelven sin IA (RN-4.3): «sí»/«no», número de opción, placa, código, hora, número o el valor pedido.
 *
 * Cada método devuelve [estado del mensaje, motivo] para que ServicioEntrada cierre el mensaje.
 */
class FlujoOperaciones
{
    private const MAX_OPCIONES = 5;

    public function __construct(
        private readonly ResolutorViaje $resolutor,
        private readonly ServicioOperaciones $operaciones,
        private readonly ServicioNotificaciones $notificaciones,
        private readonly ServicioParametros $parametros,
        private readonly ParserSalida $parserSalida,
        private readonly ParserOperaciones $parserOperaciones,
        private readonly EvaluadorPermisos $permisos,
    ) {}

    /** Primera vez: una Interpretacion de corrección o cancelación (del parser o de la IA). */
    public function iniciar(object $msg, object $remitente, array $interp, string $por): array
    {
        $ctx = [
            'flujo' => 'operacion', 'intencion' => $interp['intencion'], 'referencia' => $interp['referencia_viaje'],
            'operaciones' => $interp['operaciones'], 'interpretado_por' => $por, 'texto' => (string) $msg->texto,
            'viaje_id' => null,
        ];

        return $this->avanzar($msg, $remitente, $ctx, null);
    }

    /** ¿La conversación abierta es de este flujo? */
    public static function esDelFlujo(object $conversacion): bool
    {
        return in_array($conversacion->tipo, ['elegir_viaje', 'confirmar_operaciones'], true)
            || (json_decode($conversacion->contexto, true)['flujo'] ?? null) === 'operacion';
    }

    /**
     * Respuesta a una conversación abierta del flujo. null = el mensaje no es una respuesta (se trata como nuevo).
     */
    public function responder(object $msg, object $remitente, object $conv): ?array
    {
        $ctx = json_decode($conv->contexto, true);
        $texto = trim((string) $msg->texto);

        if ($conv->tipo === 'confirmar_operaciones') {
            if (ParserOperaciones::esSi($texto)) {
                $r = $this->operaciones->aplicar($ctx['operacion_id'], (int) $remitente->identidad_id);
                $this->cerrar($conv, 'resuelta');
                if ($r['resultado'] === 'conflicto') {
                    $this->responderTexto($msg, $remitente, $r['detalle']);
                } elseif ($r['resultado'] === 'rechazada') {
                    $this->responderTexto($msg, $remitente, '❌ '.$r['detalle']);
                } elseif ($r['resultado'] === 'ya_procesada') {
                    $this->responderTexto($msg, $remitente, 'Esa operación ya fue procesada.');
                }

                return ['procesado', $r['resultado']];
            }
            if (ParserOperaciones::esNo($texto)) {
                $this->operaciones->descartar($ctx['operacion_id'], 'descartada_por_usuario');
                $this->cerrar($conv, 'resuelta');
                $this->responderTexto($msg, $remitente, 'Listo, descarté los cambios. El viaje no se modificó.');

                return ['procesado', 'descartada'];
            }

            return null;
        }

        // A1 (QA 3.6): una orden CORREGIR/CANCELAR nunca es la respuesta a una pregunta: es un mensaje nuevo
        if ($this->parserOperaciones->interpretar($texto) !== null) {
            return null;
        }
        $ctx['texto'] .= "\n— respuesta —\n".$texto;

        if ($conv->tipo === 'elegir_viaje') {
            $elegido = $this->elegirViaje($ctx, $texto);
            if ($elegido === null) {
                return null;
            }
            if ($elegido === []) {
                $this->responderTexto($msg, $remitente, "No encontré ese viaje. {$conv->pregunta}");
                $this->renovar($conv);

                return ['esperando_respuesta', 'viaje_no_encontrado'];
            }
            if (isset($elegido['referencia'])) {   // B1: placa o código sin opciones previas → se resuelve de nuevo
                $ctx['referencia'] = $elegido['referencia'];
            } else {
                $ctx['viaje_id'] = $elegido[0];
            }

            return $this->avanzar($msg, $remitente, $ctx, $conv);
        }

        // faltan_datos del flujo: el texto es el valor pedido; si no sirve, se trata como mensaje nuevo (no atrapa)
        if (! $this->completar($ctx, $texto)) {
            return null;
        }

        return $this->avanzar($msg, $remitente, $ctx, $conv);
    }

    /** Conversación reemplazada por un mensaje nuevo (RN-4.1): se descarta lo pendiente y se avisa. */
    public function abandonar(object $msg, object $remitente, object $conv): void
    {
        $ctx = json_decode($conv->contexto, true);
        if ($conv->tipo === 'confirmar_operaciones') {
            $this->operaciones->descartar($ctx['operacion_id'], 'reemplazada_por_mensaje_nuevo');
        }
        $this->cerrar($conv, 'cancelada');
        $this->notificaciones->alActor('operacion.resultado', (int) $remitente->persona_id, (int) $remitente->identidad_id,
            "mensaje:{$msg->id}:conversacion.cancelada", ['resultado' => 'Dejé sin efecto la corrección pendiente; atiendo tu mensaje nuevo.', 'codigo_viaje' => '']);
    }

    // ------------------------------------------------------------------ internos

    private function avanzar(object $msg, object $remitente, array $ctx, ?object $conv): array
    {
        $personaId = (int) $remitente->persona_id;
        if ($ctx['viaje_id'] === null) {
            $candidatos = $this->resolutor->candidatos($ctx['referencia'], $personaId);
            if ($candidatos === []) {
                $ref = $ctx['referencia'];
                if (($ref['tipo'] ?? 'contexto') === 'contexto' || ($ref['valor'] ?? null) === null) {
                    // CA-N05: sin viaje en contexto se pregunta cuál
                    return $this->abrir($msg, $remitente, $conv, 'elegir_viaje', ['opciones_viaje' => []] + $ctx,
                        '¿De qué viaje? Envía la placa o el código del viaje.', []);
                }
                $this->cerrar($conv, 'resuelta');
                $this->responderTexto($msg, $remitente, "No encontré un viaje con {$ref['tipo']} {$ref['valor']} que se pueda modificar. No cambié nada.");

                return ['procesado', 'viaje_no_encontrado'];   // CA-N04
            }
            if (count($candidatos) > 1) {   // M1 (QA 3.6): no mostrar viajes de fundos sin permiso
                $permiso = $ctx['intencion'] === 'cancelar_viaje' ? 'viaje.cancelar' : 'viaje.corregir';
                $candidatos = array_values(array_filter($candidatos,
                    fn ($v) => $this->permisos->puede($personaId, $permiso, (int) $v->fundo_id)));
                if ($candidatos === []) {
                    $this->cerrar($conv, 'resuelta');
                    $this->responderTexto($msg, $remitente, 'No encontré un viaje que puedas modificar. No cambié nada.');

                    return ['procesado', 'viaje_no_encontrado'];
                }
            }
            if (count($candidatos) > 1) {   // CA-N04: opciones numeradas, sin cambios
                $opciones = [];
                foreach (array_slice($candidatos, 0, self::MAX_OPCIONES) as $n => $v) {
                    $d = DatosViaje::de($v->id);
                    $opciones[] = ['numero' => $n + 1, 'viaje_id' => $v->id, 'codigo' => $v->codigo, 'placa' => $d['placa'],
                        'texto' => "{$v->codigo} · {$d['placa']} → {$d['destino']} · {$d['fecha_salida']} {$d['hora_salida']} · {$d['estado_viaje']}"];
                }

                return $this->abrir($msg, $remitente, $conv, 'elegir_viaje', ['opciones_viaje' => $opciones] + $ctx,
                    'Encontré varios viajes. ¿Cuál? Responde con el número.', $opciones);
            }
            $ctx['viaje_id'] = $candidatos[0]->id;
        }

        $origenId = $conv !== null ? (int) $conv->mensaje_id : (int) $msg->id;
        $r = $this->operaciones->proponer($ctx['viaje_id'], $ctx['intencion'], $ctx['operaciones'], [
            'actor_id' => $personaId, 'identidad_id' => (int) $remitente->identidad_id, 'canal' => 'whatsapp',
            'mensaje_id' => $origenId, 'texto' => mb_substr($ctx['texto'], 0, 4000),
            'interpretado_por' => $ctx['interpretado_por'], 'confirmar' => $ctx['respuesta_libre'] ?? false,
        ]);

        switch ($r['resultado']) {
            case 'falta':
                $ctx['falta'] = ['indice' => $r['indice'], 'campo' => $r['campo'], 'opciones' => $r['opciones']];

                return $this->abrir($msg, $remitente, $conv, 'faltan_datos', $ctx, $r['pregunta'], $r['opciones']);

            case 'confirmar':
                $this->abrir($msg, $remitente, $conv, 'confirmar_operaciones', ['operacion_id' => $r['operacion_id']] + $ctx,
                    'Responde SÍ para aplicar o NO para descartar.', null);
                $this->notificaciones->alActor('operacion.confirmar', $personaId, (int) $remitente->identidad_id,
                    "mensaje:{$msg->id}:operacion.confirmar", $r['datos'], $ctx['viaje_id']);

                return ['esperando_respuesta', 'confirmacion'];

            case 'aplicada':
                $this->cerrar($conv, 'resuelta');

                return ['procesado', 'aplicada'];

            default:   // rechazada, conflicto
                $this->cerrar($conv, 'resuelta');
                $this->responderTexto($msg, $remitente, ($r['resultado'] === 'conflicto' ? '' : '❌ ').$r['detalle']);

                return ['procesado', $r['codigo'] ?? $r['resultado']];
        }
    }

    /** @return array|null [viaje_id] elegido, ['referencia' => …] para resolver, [] si no se encontró, null si no es respuesta */
    private function elegirViaje(array $ctx, string $texto): ?array
    {
        $opciones = $ctx['opciones_viaje'] ?? [];
        $n = ParserOperaciones::opcion($texto);
        if ($n !== null && $opciones !== []) {
            return isset($opciones[$n - 1]) ? [$opciones[$n - 1]['viaje_id']] : [];
        }
        $esCodigo = ResolutorViaje::esCodigo($texto);
        if (! $esCodigo && ! (Normalizador::placaValida($texto) && mb_strlen($texto) <= 10)) {
            return null;
        }
        foreach ($opciones as $o) {
            if (($esCodigo && Normalizador::clave($texto) === $o['codigo'])
                || (! $esCodigo && Normalizador::placa($texto) === Normalizador::placa($o['placa']))) {
                return [$o['viaje_id']];
            }
        }
        if ($opciones !== []) {
            return [];
        }

        return ['referencia' => ['tipo' => $esCodigo ? 'codigo' : 'placa', 'valor' => $texto]];
    }

    /** Pone la respuesta en el borrador. false si no sirve para lo que se preguntó. */
    private function completar(array &$ctx, string $texto): bool
    {
        $f = $ctx['falta'];
        $i = $f['indice'];
        $op = &$ctx['operaciones'][$i];
        switch ($f['campo']) {
            case 'lote':
                $n = ParserOperaciones::opcion($texto);
                if ($n !== null && isset($f['opciones'][$n - 1])) {
                    $op['lote_id'] = $f['opciones'][$n - 1]['lote_id'];

                    return true;
                }
                foreach ($f['opciones'] as $o) {
                    if (Normalizador::clave($o['lote']) === Normalizador::clave($texto)) {
                        $op['lote_id'] = $o['lote_id'];

                        return true;
                    }
                }

                return false;

            case 'delta':
                if (! preg_match('/^([+-]?)\s*(\d{1,6})$/u', $texto, $m)) {
                    return false;
                }
                $op['delta'] = ($m[1] === '-' ? -1 : 1) * (int) $m[2];

                return true;

            case 'lote_nuevo':
                $ln = $this->loteDeTexto($texto);
                if ($ln === null) {
                    return false;
                }
                $op['lote_nuevo'] = array_merge($op['lote_nuevo'] ?? [], array_filter($ln, fn ($v) => $v !== null));

                return true;

            case 'motivo':
                $op['motivo'] = mb_substr($texto, 0, 300);
                $ctx['respuesta_libre'] = true;

                return true;

            default:
                if (str_starts_with($f['campo'], 'lote_nuevo.')) {   // un solo dato del lote nuevo (CA-N09)
                    $c = substr($f['campo'], 11);
                    $valor = in_array($c, ['jabas', 'parihuelas'], true) ? Normalizador::entero($texto) : $texto;
                    if ($valor === null) {
                        return false;
                    }
                    if (is_string($valor) && mb_strlen($valor) > 60) {
                        return false;
                    }
                    $op['lote_nuevo'] ??= ['lote' => null, 'variedad' => null, 'jabas' => null, 'parihuelas' => null];
                    $op['lote_nuevo'][$c] = $valor;

                    return true;
                }
                if (mb_strlen($texto) > 120) {
                    return false;
                }
                $op['valor_nuevo'] = $texto;   // valor_nuevo: el texto libre siempre se confirma antes de aplicar
                $ctx['respuesta_libre'] = true;

                return true;
        }
    }

    /** «LOTE H9 / VARIEDAD … / JABAS 50 / PARIHUELAS 1» o «H9 AUTUMN CRISP 50 1». */
    private function loteDeTexto(string $texto): ?array
    {
        $lotes = $this->parserSalida->interpretar($texto, parcial: true)['salida']['lotes'] ?? [];
        if ($lotes !== []) {
            return $lotes[0];
        }
        if (preg_match('/^(\S+)\s+(.+?)\s+(\d+)\s*(?:jabas?)?[\s,]+(\d+)\s*(?:parihuelas?)?$/iu', trim($texto), $m)) {
            return ['lote' => $m[1], 'variedad' => trim($m[2], ' ,'), 'jabas' => (int) $m[3], 'parihuelas' => (int) $m[4]];
        }

        return null;
    }

    private function abrir(object $msg, object $remitente, ?object $conv, string $tipo, array $ctx, string $pregunta, ?array $opciones): array
    {
        $expira = DB::raw('now() + make_interval(mins => '.(int) $this->parametros->valor('conversacion.ttl_min').')');
        $contexto = json_encode($ctx, JSON_UNESCAPED_UNICODE);
        if ($conv !== null) {
            DB::table('core.conversaciones')->where('id', $conv->id)
                ->update(['tipo' => $tipo, 'contexto' => $contexto, 'pregunta' => $pregunta, 'expira_en' => $expira]);
        } else {
            $this->operaciones->descartarAbiertas((int) $remitente->persona_id);
            DB::table('core.conversaciones')->where('persona_id', $remitente->persona_id)->where('estado', 'abierta')
                ->update(['estado' => 'cancelada']);
            DB::table('core.conversaciones')->insert([
                'persona_id' => $remitente->persona_id, 'tipo' => $tipo, 'contexto' => $contexto,
                'pregunta' => $pregunta, 'mensaje_id' => $msg->id, 'expira_en' => $expira,
            ]);
        }
        if ($opciones !== null) {
            $this->preguntar($msg, $remitente, $pregunta, $opciones);
        }

        return ['esperando_respuesta', $tipo];
    }

    private function preguntar(object $msg, object $remitente, string $pregunta, array $opciones): void
    {
        $this->notificaciones->alActor('conversacion.pregunta', (int) $remitente->persona_id, (int) $remitente->identidad_id,
            "mensaje:{$msg->id}:conversacion.pregunta", ['pregunta' => $pregunta,
                'opciones' => array_map(fn ($o) => ['numero' => $o['numero'], 'texto' => $o['texto']], $opciones)]);
    }

    private function responderTexto(object $msg, object $remitente, string $texto): void
    {
        $this->notificaciones->alActor('operacion.resultado', (int) $remitente->persona_id, (int) $remitente->identidad_id,
            "mensaje:{$msg->id}:operacion.resultado", ['resultado' => $texto, 'codigo_viaje' => '']);
    }

    private function renovar(object $conv): void
    {
        DB::table('core.conversaciones')->where('id', $conv->id)->update([
            'expira_en' => DB::raw('now() + make_interval(mins => '.(int) $this->parametros->valor('conversacion.ttl_min').')'),
        ]);
    }

    private function cerrar(?object $conv, string $estado): void
    {
        if ($conv !== null) {
            DB::table('core.conversaciones')->where('id', $conv->id)->where('estado', 'abierta')->update(['estado' => $estado]);
        }
    }
}
