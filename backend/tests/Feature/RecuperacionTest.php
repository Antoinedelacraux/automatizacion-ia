<?php

namespace Tests\Feature;

use App\Dominio\Parametros\ServicioParametros;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\EscenarioSalida;
use Tests\TestCase;

/** Fase 3.10 — recuperación de mensajes de WhatsApp perdidos (CA-W05, contrato C11, ADR-020). */
class RecuperacionTest extends TestCase
{
    use DatabaseTransactions, EscenarioSalida;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();   // reloj 2026-11-28 09:30 Lima (14:30 UTC)
    }

    private function llamar(string $ruta, array $cuerpo = [], bool $conToken = true): TestResponse
    {
        $r = $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/recuperacion/'.$ruta, $cuerpo,
            $conToken ? ['Authorization' => "Bearer {$this->token}"] : []);
        $this->serverVariables = [];

        return $r;
    }

    private function entrante(string $id, string $estado, string $instancia = 'bot-prueba', array $extra = []): int
    {
        return (int) DB::table('core.inbound_messages')->insertGetId($extra + ['canal' => 'whatsapp', 'instancia' => $instancia,
            'provider_message_id' => $id, 'remitente_tipo' => 'phone', 'remitente_id' => '51900000091', 'tipo' => 'texto',
            'texto' => 'Hola', 'enviado_en' => now(), 'estado' => $estado, 'payload_crudo' => '{}']);
    }

    private function corrida(int $id): object
    {
        $e = DB::table('core.tareas_ejecuciones')->where('id', $id)->first();
        $e->resumen = json_decode($e->resumen, true);

        return $e;
    }

    public function test_ventana_abre_una_corrida_en_utc_y_se_apaga_o_rechaza_valores_invertidos(): void
    {
        $v = $this->llamar('ventana')->assertOk()->json();
        $this->assertSame(['activa' => true, 'desde' => '2026-11-28T11:30:00Z', 'hasta' => '2026-11-28T14:25:00Z'],
            array_diff_key($v, ['ejecucion_id' => 1]));
        $this->assertSame('en_curso', $this->corrida($v['ejecucion_id'])->estado);

        $p = app(ServicioParametros::class);
        $p->guardar('recuperacion.ventana_min', 60);
        $p->guardar('recuperacion.margen_min', 10);
        $this->llamar('ventana')->assertJson(['desde' => '2026-11-28T13:30:00Z', 'hasta' => '2026-11-28T14:20:00Z']);

        $p->guardar('recuperacion.ventana_min', 20);
        $p->guardar('recuperacion.margen_min', 30);   // B2: invertida → no corre y queda el error
        $this->llamar('ventana')->assertExactJson(['activa' => false, 'motivo' => 'ventana_invalida']);
        $this->assertTrue(DB::table('core.error_log')->where('detalle_origen', 'recuperacion')->exists());

        $p->guardar('automatizacion.recuperacion.activa', false);
        $this->llamar('ventana')->assertExactJson(['activa' => false, 'motivo' => 'automatizacion_desactivada']);
    }

    public function test_corrida_sin_cierre_queda_como_error_en_la_siguiente(): void
    {
        $vieja = $this->llamar('ventana')->json('ejecucion_id');   // p. ej. ninguna instancia conectada: nadie la cierra
        DB::table('core.tareas_ejecuciones')->where('id', $vieja)->update(['iniciada_en' => now()->subMinutes(20)]);
        $nueva = $this->llamar('ventana')->json('ejecucion_id');

        $this->assertSame('error', $this->corrida($vieja)->estado);
        $this->assertSame('sin_cierre', $this->corrida($vieja)->resumen['motivo']);
        $this->assertSame('en_curso', $this->corrida($nueva)->estado);
    }

    public function test_faltantes_incluye_los_no_terminados_recientes_y_suma_sin_ids(): void
    {
        $this->entrante('R-PROCESADO', 'procesado');
        $this->entrante('R-RECIBIDO', 'recibido');          // un intento anterior falló antes de terminar
        $this->entrante('R-ATASCADO', 'recibido', 'bot-prueba', ['recibido_en' => now()->subMinutes(45)]);   // M4: no más
        $this->entrante('R-OTRA', 'procesado', 'otra-instancia');
        $this->entrante('R-NOAUT', 'no_autorizado');        // ya se decidió: no se reprocesa
        $ej = $this->llamar('ventana')->json('ejecucion_id');

        $r = $this->llamar('faltantes', ['ejecucion_id' => $ej, 'canal' => 'whatsapp', 'instancia' => 'bot-prueba',
            'ids' => ['R-PROCESADO', 'R-RECIBIDO', 'R-ATASCADO', 'R-OTRA', 'R-NUEVO', 'R-PROCESADO', 'R-NOAUT']])->assertOk()->json();
        $this->assertSame(['R-RECIBIDO', 'R-OTRA', 'R-NUEVO'], $r['faltantes']);
        $this->llamar('faltantes', ['ejecucion_id' => $ej, 'canal' => 'whatsapp', 'instancia' => 'otra-instancia',
            'ids' => ['R-OTRA'], 'truncado' => true])->assertExactJson(['faltantes' => []]);

        $e = $this->corrida($ej);
        $this->assertSame('ok', $e->estado);
        $this->assertNotNull($e->terminada_en);
        $this->assertEquals(['instancias' => 2, 'revisados' => 7, 'faltantes' => 3, 'truncado' => true], $e->resumen);
        $this->assertStringNotContainsString('R-', json_encode($e->resumen));
    }

    public function test_faltantes_por_corrida_tienen_tope(): void
    {
        $ej = $this->llamar('ventana')->json('ejecucion_id');
        $ids = array_map(fn ($i) => sprintf('N-%04d', $i), range(1, 250));
        $r = $this->llamar('faltantes', ['ejecucion_id' => $ej, 'canal' => 'whatsapp', 'instancia' => 'bot-prueba', 'ids' => $ids])->json();

        $this->assertSame(array_slice($ids, 0, 200), $r['faltantes'], 'los más antiguos primero; el resto en la siguiente corrida');
        $this->assertTrue($this->corrida($ej)->resumen['truncado']);
    }

    public function test_validacion_y_token(): void
    {
        $ej = $this->llamar('ventana')->json('ejecucion_id');
        $base = ['ejecucion_id' => $ej, 'canal' => 'whatsapp', 'instancia' => 'bot-prueba', 'ids' => ['A']];
        $this->llamar('faltantes', $base, false)->assertUnauthorized();
        $this->llamar('ventana', [], false)->assertUnauthorized();
        $this->llamar('faltantes', ['canal' => 'telegram'] + $base)->assertUnprocessable();
        $this->llamar('faltantes', ['ids' => array_map(fn ($i) => "id-{$i}", range(1, 1001))] + $base)->assertUnprocessable();
        $this->llamar('faltantes', ['ids' => [str_repeat('x', 201)]] + $base)->assertUnprocessable();
        $this->llamar('faltantes', array_diff_key($base, ['ejecucion_id' => 1]))->assertUnprocessable();
        $this->llamar('faltantes', ['ejecucion_id' => 999999999] + $base)->assertNotFound();
        $this->assertSame('en_curso', $this->corrida($ej)->estado);
    }

    /** M1: un texto recuperado tarde no se procesa si la persona ya escribió después (pudo reenviarlo). */
    public function test_texto_recuperado_desfasado_queda_para_revision(): void
    {
        $persona = $this->registrador;
        $this->entrante('POSTERIOR', 'procesado', 'bot-prueba', ['persona_id' => $persona,
            'enviado_en' => '2026-11-28T09:20:00-05:00']);

        $r = $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/mensajes', [
            'canal' => 'whatsapp', 'instancia' => 'bot-prueba', 'provider_message_id' => 'RECUPERADO-1',
            'remitente' => ['tipo' => 'phone', 'id' => $this->numeroRegistrador, 'alt_id' => null],
            'tipo' => 'texto', 'texto' => "FUNDO PROCOM\nDESTINO SAFCO", 'media' => null,
            'enviado_en' => '2026-11-28T09:10:00-05:00', 'payload_crudo' => ['event' => 'messages.upsert'], 'recuperado' => true,
        ], ['Authorization' => "Bearer {$this->token}"])->assertOk()->json();
        $this->serverVariables = [];

        $this->assertSame('ninguna', $r['accion']);
        $this->assertSame('recuperado_desfasado', $r['motivo']);
        $m = DB::table('core.inbound_messages')->where('provider_message_id', 'RECUPERADO-1')->first();
        $this->assertSame('ignorado', $m->estado);
        $this->assertTrue(DB::table('core.error_log')->where('mensaje_id', $m->id)->where('detalle_origen', 'recuperacion')->exists());
        $this->assertSame(0, DB::table('transporte.viajes')->where('mensaje_origen_id', $m->id)->count());
        $this->assertSame(0, DB::table('notif.mensajes_salida')->where('persona_id', $persona)->count(), 'sin respuesta');

        // sin mensajes posteriores, el recuperado se atiende como cualquier otro
        $r2 = $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/mensajes', [
            'canal' => 'whatsapp', 'instancia' => 'bot-prueba', 'provider_message_id' => 'RECUPERADO-2',
            'remitente' => ['tipo' => 'phone', 'id' => $this->numeroRegistrador, 'alt_id' => null],
            'tipo' => 'texto', 'texto' => 'Hola', 'media' => null,
            'enviado_en' => '2026-11-28T09:25:00-05:00', 'payload_crudo' => [], 'recuperado' => true,
        ], ['Authorization' => "Bearer {$this->token}"])->assertOk()->json();
        $this->assertNotSame('recuperado_desfasado', $r2['motivo'] ?? null);
    }
}
