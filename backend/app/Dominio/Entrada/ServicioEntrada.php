<?php

namespace App\Dominio\Entrada;

use App\Dominio\IA\ServicioIA;
use App\Dominio\Interpretacion\ParserOperaciones;
use App\Dominio\Interpretacion\ParserSalida;
use App\Dominio\Llegadas\ServicioLlegadas;
use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Operaciones\ServicioOperaciones;
use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Texto\Normalizador;
use App\Dominio\Viajes\NormalizadorSalida;
use App\Dominio\Viajes\ServicioRegistro;
use Illuminate\Support\Facades\DB;

/**
 * Entrada de mensajes (RN-0, RN-1, RN-4): POST /interno/mensajes y POST /interno/ia/resultado.
 * Devuelve siempre una AccionSiguiente (contrato C3); las respuestas al usuario se encolan, nunca viajan aquí.
 *
 * Orden: idempotencia por id del proveedor → remitente autorizado → duplicado por contenido → conversación abierta
 * → parser determinista (salida, CORREGIR/CANCELAR) → IA (solo si el parser no resuelve) → registro u operación (3.6).
 */
class ServicioEntrada
{
    public function __construct(
        private readonly ParserSalida $parser,
        private readonly NormalizadorSalida $normalizador,
        private readonly ServicioRegistro $registro,
        private readonly ServicioIA $ia,
        private readonly ServicioNotificaciones $notificaciones,
        private readonly ServicioParametros $parametros,
        private readonly ParserOperaciones $parserOperaciones,
        private readonly FlujoOperaciones $flujo,
        private readonly ServicioOperaciones $operaciones,
        private readonly ServicioLlegadas $llegadas,
    ) {}

    /** @param array $m MensajeEntrante (contrato C2), ya validado por el controlador */
    public function recibir(array $m): array
    {
        $texto = $m['texto'] === null ? null : trim($m['texto']);
        $insertados = DB::table('core.inbound_messages')->insertOrIgnore([
            'canal' => $m['canal'], 'instancia' => $m['instancia'], 'provider_message_id' => $m['provider_message_id'],
            'remitente_tipo' => $m['remitente']['tipo'], 'remitente_id' => $m['remitente']['id'],
            'remitente_alt_id' => $m['remitente']['alt_id'] ?? null,
            'tipo' => $m['tipo'], 'texto' => $texto, 'enviado_en' => $m['enviado_en'],
            'contenido_hash' => $texto ? Normalizador::hashTexto($texto) : null,
            'payload_crudo' => json_encode($m['payload_crudo'] ?? new \stdClass, JSON_UNESCAPED_UNICODE),
        ]);
        $id = (int) DB::table('core.inbound_messages')->where('canal', $m['canal'])->where('instancia', $m['instancia'])
            ->where('provider_message_id', $m['provider_message_id'])->value('id');
        if ($insertados === 0
            && DB::table('core.inbound_messages')->where('id', $id)->value('estado') !== 'recibido') {
            return $this->accion($id, 'ninguna', 'duplicado');   // RN-0.1: mismo id del proveedor
        }
        // (si sigue en «recibido», un intento anterior falló antes de terminar: el reintento de n8n lo reprocesa)

        $remitente = $this->identificar($m['canal'], $m['remitente']['tipo'], $m['remitente']['id'], $m['remitente']['alt_id'] ?? null);
        if ($remitente === null) {
            $this->estado($id, 'no_autorizado');   // RF-ING-05: sin respuesta; queda para revisión
            return $this->accion($id, 'ninguna', 'no_autorizado');
        }
        DB::table('core.inbound_messages')->where('id', $id)->update(['persona_id' => $remitente->persona_id]);

        if ($m['tipo'] === 'imagen') {
            // RN-5 / ADR-008: la foto no pasa por la IA; si es de un conductor, n8n descarga el medio y lo sube a
            // POST /interno/evidencias. La leyenda de la imagen no se interpreta. Con bloqueo y nueva verificación:
            // un reintento del webhook y una reinyección de la recuperación pueden llegar a la vez (ADR-020).
            return DB::transaction(function () use ($id, $remitente) {
                $msg = DB::table('core.inbound_messages')->where('id', $id)->lockForUpdate()->first();
                if ($msg->estado !== 'recibido') {
                    return $this->accion($id, 'ninguna', 'ya_procesado');
                }
                [$estado, $motivo, $medio] = $this->llegadas->alRecibirImagen($msg, (int) $remitente->persona_id);
                $this->estado($id, $estado, ['motivo' => $motivo], 'llegada', 'ninguno');

                return ['inbound_message_id' => $id, 'accion' => $medio === null ? 'ninguna' : 'descargar_medio',
                    'motivo' => $motivo, 'pedido_ia' => null, 'medio' => $medio];
            });
        }
        if ($m['tipo'] !== 'texto' || $texto === null || $texto === '') {
            $this->estado($id, 'ignorado', ['motivo' => 'sin_texto']);
            return $this->accion($id, 'ninguna', 'ignorado');
        }
        if (($m['recuperado'] ?? false) === true && $this->desfasado($id, (int) $remitente->persona_id)) {
            // ADR-020: un texto recuperado tarde, cuando la persona ya escribió después (pudo reenviarlo o seguir otra
            // conversación), no se procesa solo: queda para revisión en Mensajes recibidos y en Sistema.
            $this->estado($id, 'ignorado', ['motivo' => 'recuperado_desfasado']);
            DB::table('core.error_log')->insert(['origen' => 'backend', 'detalle_origen' => 'recuperacion', 'mensaje_id' => $id,
                'error' => 'Mensaje recuperado tarde: la persona ya escribió después. Revisar en Mensajes recibidos.']);

            return $this->accion($id, 'ninguna', 'recuperado_desfasado');
        }

        try {
            return DB::transaction(fn () => $this->procesar($id, $remitente));
        } catch (\Throwable $e) {
            // el mensaje queda en «recibido» (rollback) para que el reintento lo procese; el fallo queda registrado
            DB::table('core.error_log')->insert([
                'origen' => 'backend', 'detalle_origen' => 'entrada', 'mensaje_id' => $id,
                'error' => mb_substr($e::class.': '.$e->getMessage(), 0, 500),
            ]);
            throw $e;
        }
    }

    /** ¿La persona tiene un mensaje posterior (por hora de envío) que ya se atendió? */
    private function desfasado(int $id, int $personaId): bool
    {
        $enviado = DB::table('core.inbound_messages')->where('id', $id)->value('enviado_en');

        return DB::table('core.inbound_messages')->where('persona_id', $personaId)->where('id', '<>', $id)
            ->where('enviado_en', '>', $enviado)->whereNotIn('estado', ['recibido', 'ignorado', 'no_autorizado'])
            ->exists();
    }

    /** Resultado de un pedido a la IA (contrato C4). */
    public function resultadoIA(int $llamadaId, bool $ok, ?string $contenido, array $usage, ?int $latenciaMs, ?string $error): array
    {
        $llamada = DB::table('ia.llamadas')->where('id', $llamadaId)->first();
        if ($llamada === null) {
            return ['aceptado' => false, 'motivo' => 'no_existe'];
        }

        return DB::transaction(function () use ($llamada, $ok, $contenido, $usage, $latenciaMs, $error) {
            $msg = DB::table('core.inbound_messages')->where('id', $llamada->inbound_message_id)->lockForUpdate()->first();
            $r = $this->ia->registrarResultado((int) $llamada->id, $ok, $contenido, $usage, $latenciaMs, $error, (string) $msg->texto);
            if (! $r['aceptado']) {
                return ['aceptado' => false, 'motivo' => 'ya_respondida'] + $this->accion((int) $msg->id, 'ninguna', 'ya_respondida');
            }
            $remitente = $this->identificar($msg->canal, $msg->remitente_tipo, $msg->remitente_id, $msg->remitente_alt_id);
            if ($remitente === null || $msg->estado !== 'procesando') {
                return ['aceptado' => true] + $this->accion((int) $msg->id, 'ninguna', 'mensaje_cerrado');
            }

            if ($r['interpretacion'] === null) {
                // RN-9.3: un reintento con el error; si vuelve a fallar, se pide reformular
                if ((int) $llamada->intento === 1 && $this->ia->impedimento($remitente->persona_id, $msg->texto) === null) {
                    $pedido = $this->ia->pedir((int) $msg->id, $remitente->persona_id, $msg->texto, 2, implode('; ', $r['errores']));

                    return ['aceptado' => true] + $this->accion((int) $msg->id, 'interpretar_ia', 'reintento', $pedido);
                }
                $this->responder($msg, $remitente, 'operacion.resultado', ['resultado' =>
                    "No pude entender el mensaje. Envíalo de nuevo con el formato estándar:\n".self::EJEMPLO]);
                $this->estado((int) $msg->id, 'error', ['motivo' => 'ia_invalida', 'errores' => $r['errores']]);

                return ['aceptado' => true] + $this->accion((int) $msg->id, 'ninguna', 'ia_invalida');
            }

            return ['aceptado' => true] + $this->continuar($msg, $remitente, $r['interpretacion'], 'ia');
        });
    }

    private const EJEMPLO = "FUNDO …\nDESTINO …\nCONDUCTOR …\nLICENCIA …\nMARCA …\nPLACA …\nFECHA dd/mm/aaaa\nHORA HH:MM\n"
        ."LOTE …\nVARIEDAD …\nJABAS …\nPARIHUELAS …\nGANCHOS …\nCOBERTORES …";

    private function procesar(int $id, object $remitente): array
    {
        $msg = DB::table('core.inbound_messages')->where('id', $id)->lockForUpdate()->first();
        if ($msg->estado !== 'recibido') {
            return $this->accion($id, 'ninguna', 'ya_procesado');
        }
        $this->estado($id, 'procesando');

        // RN-4.2: primero se cierran las conversaciones vencidas de la persona
        DB::table('core.conversaciones')->where('persona_id', $remitente->persona_id)->where('estado', 'abierta')
            ->where('expira_en', '<', DB::raw('now()'))->update(['estado' => 'expirada']);
        $this->operaciones->expirarPendientes((int) $remitente->persona_id);
        $this->llegadas->liberarElecciones((int) $remitente->persona_id);
        $conversacion = DB::table('core.conversaciones')->where('persona_id', $remitente->persona_id)
            ->where('estado', 'abierta')->lockForUpdate()->first();

        // RN-0.1: misma persona, mismo texto, dentro de la ventana. No se aplica a las respuestas de una conversación
        // abierta: «12» puede ser la respuesta correcta a dos preguntas seguidas.
        $ventana = $conversacion === null ? (int) $this->parametros->valor('inbound.dedupe_ventana_min') : 0;
        $anterior = DB::table('core.inbound_messages')
            ->where('persona_id', $remitente->persona_id)->where('contenido_hash', $msg->contenido_hash)
            ->where('id', '<', $id)->whereNotIn('estado', ['no_autorizado', 'error'])
            ->where('recibido_en', '>=', DB::raw("now() - make_interval(mins => {$ventana})"))
            ->orderByDesc('id')->first(['id']);
        // con una conversación abierta, el reenvío del mensaje que la abrió también es duplicado (CA-N19)
        $reenvio = $conversacion !== null && DB::table('core.inbound_messages')->where('id', $conversacion->mensaje_id)
            ->value('contenido_hash') === $msg->contenido_hash;
        if ($reenvio) {
            $this->responder($msg, $remitente, 'operacion.resultado', ['resultado' => "Ya recibí este mensaje. {$conversacion->pregunta}", 'codigo_viaje' => '']);
            $this->estado($id, 'duplicado', ['mensaje_original_id' => (int) $conversacion->mensaje_id]);

            return $this->accion($id, 'ninguna', 'duplicado');
        }
        if ($ventana > 0 && $anterior !== null) {
            $codigo = DB::table('transporte.viajes')->where('mensaje_origen_id', $anterior->id)->value('codigo');
            $this->responder($msg, $remitente, 'operacion.resultado', [
                'resultado' => $codigo ? 'Esta salida ya está registrada.' : 'Ya recibí este mensaje.',
                'codigo_viaje' => $codigo ?? '',
            ]);
            $this->estado($id, 'duplicado', ['mensaje_original_id' => (int) $anterior->id]);

            return $this->accion($id, 'ninguna', 'duplicado');
        }

        // «¿a qué viaje corresponde la foto?» (RN-5.4): un número es la respuesta; cualquier otra cosa, mensaje nuevo
        if ($conversacion !== null && $conversacion->tipo === 'elegir_viaje_evidencia') {
            $r = $this->llegadas->responderEleccion($msg, $remitente, $conversacion);
            if ($r !== null) {
                $this->estado($id, $r[0], ['motivo' => $r[1]], 'seleccion_opcion', 'parser');

                return $this->accion($id, 'ninguna', $r[1]);
            }
            DB::table('core.conversaciones')->where('id', $conversacion->id)->update(['estado' => 'cancelada']);
            $this->llegadas->liberarElecciones((int) $remitente->persona_id);
            $conversacion = null;
        }

        $interpretacion = $this->parser->interpretar($msg->texto);

        if ($conversacion !== null) {
            // un registro completo nuevo (trae fundo y lotes), no una respuesta con varias líneas
            $esRegistroNuevo = $interpretacion !== null && $interpretacion['intencion'] === 'registro_salida'
                && $interpretacion['salida']['fundo'] !== null && $interpretacion['salida']['lotes'] !== [];
            // M6 (QA 3.6): una orden CORREGIR/CANCELAR tampoco es la respuesta a la pregunta de un registro
            $esMensajeNuevo = $esRegistroNuevo || $this->parserOperaciones->interpretar($msg->texto) !== null;
            $deOperacion = FlujoOperaciones::esDelFlujo($conversacion);
            if (! $esMensajeNuevo && $deOperacion) {
                $r = $this->flujo->responder($msg, $remitente, $conversacion);
                if ($r !== null) {
                    $intencion = match ($conversacion->tipo) {
                        'confirmar_operaciones' => 'confirmacion', 'elegir_viaje' => 'seleccion_opcion', default => 'respuesta',
                    };
                    $this->estado($id, $r[0], ['motivo' => $r[1]], $intencion, 'parser');

                    return $this->accion($id, 'ninguna', $r[1]);
                }
            } elseif (! $esMensajeNuevo) {
                return $this->responderConversacion($msg, $remitente, $conversacion);
            }
            // RN-4.1: un mensaje nuevo con otra intención clara cancela la conversación (y lo pendiente)
            if ($deOperacion) {
                $this->flujo->abandonar($msg, $remitente, $conversacion);
            } else {
                DB::table('core.conversaciones')->where('id', $conversacion->id)->update(['estado' => 'cancelada']);
            }
            $interpretacion = $esRegistroNuevo ? $interpretacion : null;
        }

        if ($interpretacion !== null && $interpretacion['intencion'] !== 'irrelevante') {
            return $this->continuar($msg, $remitente, $interpretacion, 'parser');
        }

        // CORREGIR … / CANCELAR … (sin IA)
        $operacion = $this->parserOperaciones->interpretar($msg->texto);
        if ($operacion !== null) {
            return $this->continuar($msg, $remitente, $operacion, 'parser');
        }
        if ($interpretacion !== null) {
            return $this->continuar($msg, $remitente, $interpretacion, 'parser');   // saludo
        }

        // RN-4.3: «sí», «no» o un número sin nada pendiente: se responde sin IA
        if (ParserOperaciones::esSi($msg->texto) || ParserOperaciones::esNo($msg->texto) || ParserOperaciones::opcion($msg->texto) !== null) {
            $this->responder($msg, $remitente, 'operacion.resultado', ['resultado' =>
                'No tienes ninguna pregunta ni confirmación pendiente (pudo vencer). Envía de nuevo la corrección si aún hace falta.', 'codigo_viaje' => '']);
            $this->estado($id, 'procesado', ['motivo' => 'sin_conversacion'], 'confirmacion', 'parser');

            return $this->accion($id, 'ninguna', 'sin_conversacion');
        }

        // RN-9.1: el parser no resolvió → IA (salvo impedimentos: presupuesto, tope por persona, muchos lotes)
        $impedimento = $this->ia->impedimento($remitente->persona_id, $msg->texto);
        if ($impedimento !== null) {
            $this->responder($msg, $remitente, 'operacion.resultado', ['resultado' =>
                "No pude interpretar el mensaje automáticamente. Envíalo con el formato estándar:\n".self::EJEMPLO]);
            $this->estado($id, 'procesado', ['motivo' => "ia_no_disponible:{$impedimento}"], 'desconocida', 'ninguno');

            return $this->accion($id, 'ninguna', $impedimento);
        }
        $pedido = $this->ia->pedir($id, $remitente->persona_id, $msg->texto);

        return $this->accion($id, 'interpretar_ia', null, $pedido);
    }

    /** Aplica una Interpretacion válida (del parser o de la IA). */
    private function continuar(object $msg, object $remitente, array $interp, string $por, ?object $conversacion = null): array
    {
        $id = (int) $msg->id;
        switch ($interp['intencion']) {
            case 'irrelevante':
                $this->estado($id, 'procesado', null, 'irrelevante', $por);

                return $this->accion($id, 'ninguna', 'irrelevante');

            case 'registro_salida':
                return $this->registrarSalida($msg, $remitente, $interp['salida'] ?? [], $por, $conversacion);

            case 'correccion_viaje':
            case 'cancelar_viaje':
                [$estado, $motivo] = $this->flujo->iniciar($msg, $remitente, $interp, $por);
                $this->estado($id, $estado, ['motivo' => $motivo], $interp['intencion'], $por);

                return $this->accion($id, 'ninguna', $motivo);

            default:   // desconocida, respuesta sin conversación
                $this->responder($msg, $remitente, 'operacion.resultado', ['resultado' =>
                    "No entendí el mensaje. Para registrar una salida envía:\n".self::EJEMPLO]);
                $this->estado($id, 'procesado', null, $interp['intencion'], $por);

                return $this->accion($id, 'ninguna', 'desconocida');
        }
    }

    private function registrarSalida(object $msg, object $remitente, array $salida, string $por, ?object $conversacion): array
    {
        $id = (int) $msg->id;
        $n = $this->normalizador->normalizar($salida, $por);

        if ($n['registro'] === null) {
            return $this->preguntarFaltantes($msg, $remitente, $salida, $n['faltantes'], $por, $conversacion);
        }

        $origenId = $conversacion !== null ? (int) $conversacion->mensaje_id : $id;
        $origenTexto = $conversacion !== null
            ? DB::table('core.inbound_messages')->where('id', $origenId)->value('texto')."\n— respuesta —\n".$msg->texto
            : $msg->texto;
        $r = $this->registro->registrar($n['registro'], [
            'persona_id' => $remitente->persona_id, 'identidad_id' => $remitente->identidad_id,
            'mensaje_id' => $origenId, 'texto' => $origenTexto, 'canal' => 'whatsapp',
        ], $n['advertencias']);

        if ($conversacion !== null) {
            DB::table('core.conversaciones')->where('id', $conversacion->id)->update(['estado' => 'resuelta']);
        }
        if ($r['resultado'] === 'duplicado') {
            $this->responder($msg, $remitente, 'operacion.resultado',
                ['resultado' => 'Esta salida ya está registrada.', 'codigo_viaje' => $r['viaje']['codigo']]);
        } elseif ($r['resultado'] === 'rechazada') {
            $this->responder($msg, $remitente, 'operacion.resultado', ['resultado' => '❌ '.$r['errores'][0]['detalle']]);
        }
        $this->estado($id, 'procesado', $r, 'registro_salida', $por);

        return $this->accion($id, 'ninguna', $r['resultado']);
    }

    private function preguntarFaltantes(object $msg, object $remitente, array $salida, array $faltantes, string $por, ?object $conversacion): array
    {
        $pregunta = NormalizadorSalida::pregunta($faltantes);
        $contexto = json_encode(['salida' => $salida, 'faltantes' => $faltantes, 'interpretado_por' => $por], JSON_UNESCAPED_UNICODE);
        $expira = DB::raw("now() + make_interval(mins => ".(int) $this->parametros->valor('conversacion.ttl_min').')');

        if ($conversacion !== null) {
            DB::table('core.conversaciones')->where('id', $conversacion->id)
                ->update(['contexto' => $contexto, 'pregunta' => $pregunta, 'expira_en' => $expira]);
        } else {
            // RN-4.1: una sola conversación abierta por persona; la más nueva reemplaza a la anterior (p. ej. si la
            // respuesta de la IA llega después de que otro mensaje abrió una conversación)
            $this->operaciones->descartarAbiertas((int) $remitente->persona_id);   // M5 (QA 3.6)
            DB::table('core.conversaciones')->where('persona_id', $remitente->persona_id)->where('estado', 'abierta')
                ->update(['estado' => 'cancelada']);
            DB::table('core.conversaciones')->insert([
                'persona_id' => $remitente->persona_id, 'tipo' => 'faltan_datos', 'contexto' => $contexto,
                'pregunta' => $pregunta, 'mensaje_id' => $msg->id, 'expira_en' => $expira,
            ]);
        }
        $this->responder($msg, $remitente, 'conversacion.pregunta', ['pregunta' => $pregunta, 'opciones' => []]);
        $this->estado((int) $msg->id, 'esperando_respuesta', ['faltantes' => $faltantes], 'registro_salida', $por);

        return $this->accion((int) $msg->id, 'ninguna', 'pregunta');
    }

    /**
     * Respuesta a «faltan datos» sin IA (RN-4.3): líneas «ETIQUETA valor» o, si falta un solo dato, el texto tal cual.
     */
    private function responderConversacion(object $msg, object $remitente, object $conversacion): array
    {
        $ctx = json_decode($conversacion->contexto, true);
        $salida = $ctx['salida'];
        $faltantes = array_column($ctx['faltantes'], 'campo');
        $respuesta = $this->parser->interpretar($msg->texto, parcial: true)['salida'] ?? [];

        $aportado = false;
        foreach (['fundo', 'destino', 'conductor', 'licencia', 'marca', 'placa', 'fecha', 'hora', 'ganchos', 'cobertores'] as $c) {
            if (($respuesta[$c] ?? null) !== null) {
                $salida[$c] = $respuesta[$c];
                $aportado = true;
            }
        }
        foreach ($respuesta['lotes'] ?? [] as $loteResp) {
            $aportado = $this->completarLote($salida, $loteResp) || $aportado;
        }
        if (! $aportado && count($faltantes) === 1) {
            $this->asignarValor($salida, $faltantes[0], trim($msg->texto));
            $aportado = true;
        }
        if (! $aportado) {
            $this->responder($msg, $remitente, 'conversacion.pregunta', ['pregunta' => $conversacion->pregunta, 'opciones' => []]);
            $this->estado((int) $msg->id, 'esperando_respuesta', ['motivo' => 'respuesta_sin_datos'], 'respuesta', 'parser');

            return $this->accion((int) $msg->id, 'ninguna', 'pregunta');
        }

        return $this->registrarSalida($msg, $remitente, $salida, $ctx['interpretado_por'], $conversacion);
    }

    /** Completa los campos vacíos del lote con el mismo código o, si no trae código, del primero incompleto. */
    private function completarLote(array &$salida, array $resp): bool
    {
        $salida['lotes'] ??= [];
        foreach ($salida['lotes'] as $i => $lote) {
            $mismoCodigo = $resp['lote'] !== null && $lote['lote'] !== null
                && Normalizador::clave($resp['lote']) === Normalizador::clave($lote['lote']);
            $incompleto = in_array(null, $lote, true);
            if ($mismoCodigo || ($resp['lote'] === null && $incompleto) || ($lote['lote'] === null && $incompleto)) {
                foreach ($resp as $campo => $valor) {
                    if ($valor !== null && ($lote[$campo] === null || $mismoCodigo)) {
                        $salida['lotes'][$i][$campo] = $valor;
                    }
                }

                return true;
            }
        }
        if ($resp['lote'] !== null) {
            $salida['lotes'][] = $resp;   // lote nuevo (faltaban los lotes)

            return true;
        }

        return false;
    }

    private function asignarValor(array &$salida, string $campo, string $valor): void
    {
        $partes = explode('.', $campo);
        if (count($partes) === 3) {
            [, $n, $c] = $partes;
            $salida['lotes'][(int) $n - 1][$c] = in_array($c, ['jabas', 'parihuelas'], true) ? Normalizador::entero($valor) : $valor;

            return;
        }
        if ($campo !== 'lotes') {
            $salida[$campo] = $valor;
        }
    }

    /** Remitente activo: identidad activa de una persona activa, por id o por id alterno (LID). */
    private function identificar(string $canal, string $tipo, string $idRemitente, ?string $alt): ?object
    {
        return DB::table('iam.identidades as i')
            ->join('iam.personas as p', 'p.id', '=', 'i.persona_id')
            ->where('i.canal', $canal)->where('i.activo', true)->where('p.activo', true)
            ->where(fn ($q) => $q->where(fn ($q2) => $q2->where('i.tipo', $tipo)->where('i.identificador', $idRemitente))
                ->when($alt !== null && $alt !== '', fn ($q2) => $q2->orWhere('i.identificador', $alt)))
            ->orderByRaw('i.tipo = ? DESC', [$tipo])
            ->first(['i.id as identidad_id', 'p.id as persona_id']);
    }

    private function responder(object $msg, object $remitente, string $tipo, array $datos): void
    {
        $this->notificaciones->alActor($tipo, (int) $remitente->persona_id, (int) $remitente->identidad_id,
            "mensaje:{$msg->id}:{$tipo}", $datos);
    }

    private function estado(int $id, string $estado, ?array $resultado = null, ?string $intencion = null, ?string $por = null): void
    {
        DB::table('core.inbound_messages')->where('id', $id)->update(array_filter([
            'estado' => $estado,
            'resultado' => $resultado === null ? null : json_encode($resultado, JSON_UNESCAPED_UNICODE),
            'intencion' => $intencion,
            'interpretado_por' => $por === null ? null : ($por === 'panel' ? 'ninguno' : $por),
        ], fn ($v) => $v !== null));
    }

    private function accion(int $id, string $accion, ?string $motivo = null, ?array $pedido = null): array
    {
        return ['inbound_message_id' => $id, 'accion' => $accion, 'motivo' => $motivo, 'pedido_ia' => $pedido, 'medio' => null];
    }
}
