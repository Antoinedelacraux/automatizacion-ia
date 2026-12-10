<?php

namespace App\Dominio\IA;

use App\Dominio\Interpretacion\ValidadorInterpretacion;
use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Texto\Normalizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pedidos a la IA (contrato C4). El backend arma el pedido y n8n lo ejecuta: en `mock` devuelve la respuesta
 * simulada incluida en el pedido; en `live` (fase 3.9, con autorización) llama a la API. Una sola llamada por mensaje
 * e intento (índice único) y un solo resultado por pedido (RN-0.3). Sin datos de la BD ni teléfonos en el prompt.
 */
class ServicioIA
{
    public const PROMPT = 'camiones/interpretar/v2';
    public const SCHEMA = 'v2';

    public function __construct(
        private readonly ServicioParametros $parametros,
        private readonly ValidadorInterpretacion $validador,
    ) {}

    public function modo(): string
    {
        return config('plataforma.ai_mode') === 'live' ? 'live' : 'mock';   // desconocido = mock
    }

    /**
     * Motivo por el que no se debe llamar a la IA (RN-9.2, 9.5–9.7), o null si se puede.
     */
    public function impedimento(int $personaId, string $texto): ?string
    {
        if (! $this->parametros->valor('automatizacion.ia.activa')) {
            return 'ia_inactiva';
        }
        if ($this->lotesDetectados($texto) > (int) $this->parametros->valor('ia.max_lotes_texto_libre')) {
            return 'muchos_lotes';
        }
        $hoy = CarbonImmutable::now('America/Lima')->startOfDay();
        $llamadasHoy = DB::table('ia.llamadas')->where('persona_id', $personaId)->where('created_at', '>=', $hoy->toIso8601String())->count();
        if ($llamadasHoy >= (int) $this->parametros->valor('ia.max_llamadas_persona_dia')) {
            return 'limite_persona';
        }
        $gastoDia = (float) DB::table('ia.llamadas')->where('created_at', '>=', $hoy->toIso8601String())->sum('costo_usd');
        $gastoMes = (float) DB::table('ia.llamadas')->where('created_at', '>=', $hoy->startOfMonth()->toIso8601String())->sum('costo_usd');
        if ($gastoDia >= (float) $this->parametros->valor('ia.presupuesto.diario_usd')
            || $gastoMes >= (float) $this->parametros->valor('ia.presupuesto.mensual_usd')) {
            return 'presupuesto';
        }

        return null;
    }

    /** Crea el pedido (ia.llamadas en «pendiente») y devuelve el PedidoIA para n8n. */
    public function pedir(int $inboundId, int $personaId, string $texto, int $intento = 1, ?string $errorPrevio = null): array
    {
        $modo = $this->modo();
        $modelo = (string) $this->parametros->valor('ia.modelo');
        $user = '<ahora>'.CarbonImmutable::now('America/Lima')->format('Y-m-d H:i').'</ahora>'
            .($errorPrevio !== null ? "\n<error_anterior>".mb_substr($errorPrevio, 0, 500).'</error_anterior>' : '')
            ."\n<mensaje>".self::neutralizar($texto).'</mensaje>';
        $sistema = $this->sistema();
        $inputHash = hash('sha256', self::PROMPT.'|'.self::SCHEMA.'|'.Normalizador::hashTexto($texto));

        $id = (int) DB::table('ia.llamadas')->insertGetId([
            'inbound_message_id' => $inboundId, 'proposito' => 'interpretar', 'modo' => $modo, 'modelo' => $modelo,
            'prompt_version' => self::PROMPT, 'schema_version' => self::SCHEMA, 'input_hash' => $inputHash,
            'valido' => false, 'intento' => $intento, 'persona_id' => $personaId, 'estado' => 'pendiente',
        ]);

        $pedido = [
            'llamada_id' => $id,
            'modo' => $modo,
            'modelo' => $modelo,
            'prompt_version' => self::PROMPT,
            'schema_version' => self::SCHEMA,
            'max_tokens' => min(3000, 800 + 120 * max(1, $this->lotesDetectados($texto))),
            'system' => $sistema,
            'schema' => $this->schema(),
            'user' => $user,
            'fixture' => null,
            'respuesta_mock' => null,
        ];
        if ($modo === 'mock') {
            [$pedido['fixture'], $pedido['respuesta_mock']] = RespuestasSimuladas::para($texto, $intento);
        }

        return $pedido;
    }

    /**
     * Registra el resultado de un pedido. Un pedido acepta un solo resultado (RN-0.3).
     *
     * @return array{aceptado:bool, llamada?:object, interpretacion?:?array, errores?:list<string>}
     */
    public function registrarResultado(int $llamadaId, bool $ok, ?string $contenido, array $usage, ?int $latenciaMs, ?string $error, string $texto): array
    {
        $tokens = [
            'input_tokens' => max(0, (int) ($usage['input_tokens'] ?? 0)),
            'output_tokens' => max(0, (int) ($usage['output_tokens'] ?? 0)),
            'cache_read_tokens' => max(0, (int) ($usage['cache_read_input_tokens'] ?? 0)),
            'cache_write_tokens' => max(0, (int) ($usage['cache_creation_input_tokens'] ?? 0)),
        ];

        $llamada = DB::selectOne(
            "UPDATE ia.llamadas SET estado = 'respondida', respondida_en = now(), latencia_ms = ?,
                    input_tokens = ?, output_tokens = ?, cache_read_tokens = ?, cache_write_tokens = ?
              WHERE id = ? AND estado = 'pendiente'
          RETURNING *",
            [$latenciaMs, $tokens['input_tokens'], $tokens['output_tokens'], $tokens['cache_read_tokens'],
                $tokens['cache_write_tokens'], $llamadaId]);
        if ($llamada === null) {
            return ['aceptado' => false];
        }

        $costo = $llamada->modo === 'live' ? $this->costo($llamada->modelo, $tokens) : 0.0;
        $errores = [];
        $interpretacion = null;
        if (! $ok || $contenido === null) {
            $errores[] = 'La llamada falló: '.mb_substr((string) $error, 0, 300);
        } else {
            $json = json_decode($contenido, true);
            $errores = $json === null ? ['La respuesta no es JSON válido'] : $this->validador->estructura($json);
            if ($errores === []) {
                [$interpretacion] = $this->validador->exigirEvidencia($json, $texto);
            }
        }

        DB::table('ia.llamadas')->where('id', $llamadaId)->update([
            'salida' => $interpretacion === null ? null : json_encode($interpretacion, JSON_UNESCAPED_UNICODE),
            'valido' => $interpretacion !== null,
            'errores' => $errores === [] ? null : json_encode($errores, JSON_UNESCAPED_UNICODE),
            'costo_usd' => $costo,
            'estado' => $interpretacion !== null ? 'procesada' : 'error',
        ]);

        return ['aceptado' => true, 'llamada' => $llamada, 'interpretacion' => $interpretacion, 'errores' => $errores];
    }

    /** El texto del usuario no puede cerrar ni abrir las etiquetas del prompt (<mensaje>, <ahora>, …). */
    private static function neutralizar(string $texto): string
    {
        return preg_replace('/<\s*(\/?)\s*(mensaje|ahora|pendiente|error_anterior)\s*>/iu', '‹$1$2›', $texto) ?? '';
    }

    private function costo(string $modelo, array $t): float
    {
        $p = ((array) $this->parametros->valor('ia.precios'))[$modelo] ?? null;
        if ($p === null) {
            return 0.0;
        }

        return ($t['input_tokens'] * $p['in'] + $t['cache_read_tokens'] * $p['in'] * 0.1
            + $t['cache_write_tokens'] * $p['in'] * 1.25 + $t['output_tokens'] * $p['out']) / 1_000_000;
    }

    private function lotesDetectados(string $texto): int
    {
        return preg_match_all('/\blote\b/iu', $texto);
    }

    private function sistema(): string
    {
        $md = (string) @file_get_contents(self::ruta('prompts/'.self::PROMPT.'.md'));
        if (! preg_match('/^## SISTEMA\s*\n(.*?)\n## /ms', $md, $m)) {
            throw new \RuntimeException('No se encontró el bloque SISTEMA del prompt '.self::PROMPT);
        }

        return trim($m[1]);
    }

    private function schema(): array
    {
        return json_decode((string) @file_get_contents(self::ruta('schemas/camiones/ia_interpretacion.schema.json')), true, 64, JSON_THROW_ON_ERROR);
    }

    public static function ruta(string $relativa): string
    {
        return rtrim((string) config('plataforma.recursos_ia'), '/').'/'.$relativa;
    }
}
