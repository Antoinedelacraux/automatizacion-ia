<?php

namespace Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Escenario ficticio del registro de salida: fundo PROCOM, destino SAFCO, variedad AUTUMN CRISP, un registrador y
 * suscriptores. Reloj fijo en 2026-11-28 09:30 (Lima), como en el ejemplo de los requerimientos.
 */
trait EscenarioSalida
{
    use DatosDePrueba;

    protected const MENSAJE_EJEMPLO = <<<'TXT'
FUNDO: PROCOM
DESTINO: SAFCO
CONDUCTOR: Jaime Lionel Ruiz Qqueso
LICENCIA: F43099008
MARCA: JAC
PLACA: F9J-813
FECHA: 28/11/2026
HORA: 08:59
LOTE: H5
VARIEDAD: AUTUMN CRISP
JABAS: 400
PARIHUELAS: 8
LOTE: H8
JABAS: 100
PARIHUELAS: 2
GANCHOS: 0
COBERTORES: 10
TXT;

    protected int $fundo;
    protected int $destino;
    protected int $registrador;
    protected string $numeroRegistrador;
    protected string $token = 'token-de-prueba-0123456789abcdef0123456789abcdef';

    protected function prepararEscenario(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-28 09:30:00', 'America/Lima'));
        \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::now());
        config(['plataforma.interno.token' => $this->token]);

        $this->fundo = $this->crearFundoCatalogo('PROCOM', 'PRC', ['PROCOMSA']);
        $this->destino = (int) DB::table('transporte.destinos')->insertGetId(['codigo' => 'SAFCO', 'nombre' => 'Planta SAFCO']);
        DB::table('transporte.variedades')->insert(['codigo' => 'AUTUMN_CRISP', 'nombre' => 'AUTUMN CRISP', 'alias' => '{"AUTUMN"}']);

        $this->registrador = $this->crearPersona(['nombre' => 'Registrador Prueba']);
        $this->asignarRol($this->registrador, 'REGISTRADOR', $this->fundo);
        $this->numeroRegistrador = $this->numeroDe($this->crearIdentidad($this->registrador));
    }

    protected function crearFundoCatalogo(string $codigo, string $prefijo, array $alias = []): int
    {
        return (int) DB::table('transporte.fundos')->insertGetId([
            'codigo' => $codigo, 'nombre' => "Fundo {$codigo}", 'prefijo_viaje' => $prefijo,
            'alias' => '{'.implode(',', array_map(fn ($a) => '"'.$a.'"', $alias)).'}',
        ]);
    }

    protected function numeroDe(int $identidadId): string
    {
        return (string) DB::table('iam.identidades')->where('id', $identidadId)->value('identificador');
    }

    /** Suscriptor con rol (y alcance) dado, suscrito a viaje.salida de todos los fundos. */
    protected function suscriptor(string $rol, ?int $fundoRol): int
    {
        $p = $this->crearPersona();
        $this->asignarRol($p, $rol, $fundoRol);
        $this->crearIdentidad($p);
        DB::table('notif.suscripciones')->insert(['persona_id' => $p, 'tipo_codigo' => 'viaje.salida', 'fundo_id' => null]);

        return $p;
    }

    /** Envía un MensajeEntrante (C2) a la API interna como lo haría n8n. */
    protected function enviar(string $texto, ?string $id = null, ?string $numero = null): TestResponse
    {
        return $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/mensajes', [
            'canal' => 'whatsapp', 'instancia' => 'bot-prueba',
            'provider_message_id' => $id ?? 'MSG'.bin2hex(random_bytes(6)),
            'remitente' => ['tipo' => 'phone', 'id' => $numero ?? $this->numeroRegistrador, 'alt_id' => null],
            'tipo' => 'texto', 'texto' => $texto, 'media' => null,
            'enviado_en' => '2026-11-28T09:30:00-05:00', 'payload_crudo' => ['event' => 'messages.upsert'],
        ], ['Authorization' => "Bearer {$this->token}"]);
    }

    protected function resultadoIA(array $pedido, ?string $contenido = null): TestResponse
    {
        return $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/ia/resultado', [
            'llamada_id' => $pedido['llamada_id'], 'ok' => true, 'contenido' => $contenido ?? $pedido['respuesta_mock'],
            'usage' => ['input_tokens' => 0, 'output_tokens' => 0], 'latencia_ms' => 5, 'error' => null,
        ], ['Authorization' => "Bearer {$this->token}"]);
    }

    protected function viajePorPlaca(string $placa): ?object
    {
        return DB::table('transporte.viajes')->where('placa_informada', $placa)->orderByDesc('created_at')->orderByDesc('codigo')->first();
    }

    /** Mensajes encolados para una persona (más reciente primero). */
    protected function bandeja(int $personaId): \Illuminate\Support\Collection
    {
        return DB::table('notif.mensajes_salida')->where('persona_id', $personaId)->orderByDesc('id')->get();
    }

    protected function mensajeConLotes(int $n, string $placa): string
    {
        $lotes = '';
        for ($i = 1; $i <= $n; $i++) {
            $lotes .= "LOTE: L{$i}\nVARIEDAD: AUTUMN CRISP\nJABAS: 10\nPARIHUELAS: 1\n";
        }

        return "FUNDO: PROCOM\nDESTINO: SAFCO\nCONDUCTOR: Juan Prueba\nLICENCIA: Q00000001\nMARCA: JAC\n"
            ."PLACA: {$placa}\nFECHA: 28/11/2026\nHORA: 09:00\n{$lotes}GANCHOS: 0\nCOBERTORES: 0";
    }
}
