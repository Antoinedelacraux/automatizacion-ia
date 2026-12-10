<?php

namespace Tests\Feature;

use App\Dominio\Cola\ServicioCola;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\DatosDePrueba;
use Tests\TestCase;

/** Cola de salida: reintentos (CA-K06), modos (CA-K07, parte del backend) e inciertos (CA-K09). */
class ColaTest extends TestCase
{
    use DatabaseTransactions, DatosDePrueba;

    private ServicioCola $cola;
    private int $persona;
    private int $identidad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cola = app(ServicioCola::class);
        $this->persona = $this->crearPersona();
        $this->identidad = $this->crearIdentidad($this->persona);
        // aislar de mensajes que hubiera en la BD de pruebas
        DB::table('notif.mensajes_salida')->whereIn('estado', ['pendiente', 'reintentar', 'enviando'])
            ->update(['estado' => 'cancelado']);
    }

    private function mensaje(int $id): object
    {
        return DB::table('notif.mensajes_salida')->where('id', $id)->first();
    }

    /** Segundos entre proximo_intento y now() (dentro de la transacción now() es fijo). */
    private function esperaProgramada(int $id): int
    {
        return (int) DB::selectOne(
            'SELECT extract(epoch FROM proximo_intento - now())::int AS s FROM notif.mensajes_salida WHERE id = ?', [$id])->s;
    }

    private function adelantarReintento(int $id): void
    {
        DB::update("UPDATE notif.mensajes_salida SET proximo_intento = now() - interval '1 second' WHERE id = ?", [$id]);
    }

    public function test_reclamar_reserva_y_devuelve_el_destino(): void
    {
        $id = $this->encolar($this->persona, $this->identidad);

        $r = $this->cola->reclamar();

        $this->assertSame('dry_run', $r['modo']);
        $this->assertCount(1, $r['mensajes']);
        $this->assertSame($id, $r['mensajes'][0]['id']);
        $this->assertMatchesRegularExpression('/^519000\d{5}$/', $r['mensajes'][0]['destino']);
        $this->assertSame('enviando', $this->mensaje($id)->estado);
        $this->assertSame([], $this->cola->reclamar()['mensajes'], 'un mensaje reservado no se reclama de nuevo');
    }

    public function test_no_reclama_mensajes_programados_para_despues(): void
    {
        $this->encolar($this->persona, $this->identidad, true, ['programado_para' => DB::raw("now() + interval '1 hour'")]);

        $this->assertSame([], $this->cola->reclamar()['mensajes']);
    }

    public function test_reintentos_30s_2min_10min_y_luego_fallido_con_alerta(): void
    {
        $id = $this->encolar($this->persona, $this->identidad);
        $esperadas = [30, 120, 600];

        foreach ($esperadas as $i => $espera) {
            $this->assertCount(1, $this->cola->reclamar()['mensajes'], 'intento '.($i + 1));
            $r = $this->cola->registrarResultado($id, 'error_transitorio', $i + 1, null, 'timeout');
            $this->assertSame('reintentar', $r['estado']);
            $this->assertSame($espera, $this->esperaProgramada($id));
            $this->assertSame([], $this->cola->reclamar()['mensajes'], 'no se reintenta antes de la espera');
            $this->adelantarReintento($id);
        }

        $this->assertCount(1, $this->cola->reclamar()['mensajes'], 'cuarto y último intento');
        $r = $this->cola->registrarResultado($id, 'error_transitorio', 4, null, 'timeout');

        $this->assertSame('fallido', $r['estado']);
        $this->assertSame(4, (int) $this->mensaje($id)->intentos);
        $this->assertTrue(DB::table('core.error_log')->where('detalle_origen', 'cola.fallido')
            ->whereRaw("(detalle->>'mensaje_salida_id')::bigint = ?", [$id])->exists(), 'alerta operativa');
        $this->adelantarReintento($id);
        $this->assertSame([], $this->cola->reclamar()['mensajes'], 'un fallido no se reclama');
    }

    public function test_error_permanente_falla_sin_reintentar(): void
    {
        $id = $this->encolar($this->persona, $this->identidad);
        $this->cola->reclamar();

        $this->assertSame('fallido', $this->cola->registrarResultado($id, 'error_permanente', 1, null, 'número inválido')['estado']);
    }

    public function test_resultado_repetido_no_cambia_nada(): void
    {
        $id = $this->encolar($this->persona, $this->identidad);
        $this->cola->reclamar();

        $this->assertSame(['aceptado' => true, 'estado' => 'simulado'], $this->cola->registrarResultado($id, 'simulado', 1));
        $this->assertSame(['aceptado' => false, 'estado' => 'simulado'], $this->cola->registrarResultado($id, 'error_permanente', 1));
    }

    public function test_reserva_vencida_pasa_a_incierto_y_no_se_reenvia(): void
    {
        $id = $this->encolar($this->persona, $this->identidad);
        $this->cola->reclamar();
        DB::update("UPDATE notif.mensajes_salida SET bloqueado_hasta = now() - interval '1 second' WHERE id = ?", [$id]);

        $this->assertSame([], $this->cola->reclamar()['mensajes']);
        $this->assertSame('incierto', $this->mensaje($id)->estado);
        $this->assertTrue(DB::table('core.error_log')->where('detalle_origen', 'cola.incierto')->exists());
        $this->assertSame([], $this->cola->reclamar()['mensajes'], 'sigue sin reenviarse');

        // un resultado tardío aclara el caso
        $this->assertSame('enviado', $this->cola->registrarResultado($id, 'enviado', 1, 'ABC123')['estado']);
    }

    public function test_allowlist_cancela_destinatarios_que_no_son_de_prueba(): void
    {
        config(['plataforma.whatsapp_mode' => 'allowlist']);
        $real = $this->crearPersona(['es_prueba' => false]);
        $idReal = $this->encolar($real, $this->crearIdentidad($real), false);
        $idMarcadoPeroPersonaReal = $this->encolar($real, $this->crearIdentidad($real), true);
        $idPrueba = $this->encolar($this->persona, $this->identidad, true);

        $r = $this->cola->reclamar();

        $this->assertSame('allowlist', $r['modo']);
        $this->assertSame([$idPrueba], array_column($r['mensajes'], 'id'));
        $this->assertSame('cancelado', $this->mensaje($idReal)->estado);
        $this->assertSame('cancelado', $this->mensaje($idMarcadoPeroPersonaReal)->estado);
    }

    public function test_resultado_de_un_intento_anterior_no_se_aplica_al_intento_en_curso(): void
    {
        $id = $this->encolar($this->persona, $this->identidad);
        $this->cola->reclamar();
        $this->cola->registrarResultado($id, 'error_transitorio', 1, null, 'timeout');
        $this->adelantarReintento($id);
        $this->cola->reclamar();   // intento 2 en curso

        $this->assertSame(['aceptado' => false, 'estado' => 'enviando'],
            $this->cola->registrarResultado($id, 'error_permanente', 1, null, 'reenvío tardío del intento 1'));
        $this->assertSame('enviando', $this->mensaje($id)->estado);
        $this->assertSame('simulado', $this->cola->registrarResultado($id, 'simulado', 2)['estado']);
    }

    public function test_la_reserva_aplica_allowlist_aunque_no_se_haya_cancelado_antes(): void
    {
        config(['plataforma.whatsapp_mode' => 'allowlist']);
        $real = $this->crearPersona(['es_prueba' => false]);
        $idReal = $this->encolar($real, $this->crearIdentidad($real), false);

        // sin el paso de cancelación: simula un mensaje que llega entre la cancelación y la reserva
        $cola = new class(app(\App\Dominio\Parametros\ServicioParametros::class), app(\App\Dominio\Auditoria\Auditor::class), app(\App\Dominio\Notificaciones\ServicioNotificaciones::class)) extends ServicioCola
        {
            protected function cancelarNoEntregables(string $canal, string $modo): void {}
        };
        $r = $cola->reclamar()['mensajes'];

        $this->assertNotContains($idReal, array_column($r, 'id'));
    }

    public function test_persona_o_numero_desactivado_no_recibe_y_se_cancela(): void
    {
        $inactiva = $this->crearPersona();
        $idPersona = $this->encolar($inactiva, $this->crearIdentidad($inactiva));
        DB::table('iam.personas')->where('id', $inactiva)->update(['activo' => false]);
        $otra = $this->crearPersona();
        $numero = $this->crearIdentidad($otra);
        $idNumero = $this->encolar($otra, $numero);
        DB::table('iam.identidades')->where('id', $numero)->update(['es_destino' => false]);
        $idOk = $this->encolar($this->persona, $this->identidad);

        $this->assertSame([$idOk], array_column($this->cola->reclamar()['mensajes'], 'id'));
        $this->assertSame('cancelado', $this->mensaje($idPersona)->estado);
        $this->assertSame('cancelado', $this->mensaje($idNumero)->estado);
    }

    public function test_backoff_invalido_usa_valores_seguros(): void
    {
        DB::table('config.parametros')->where('clave', 'cola.backoff_s')->whereNull('fundo_id')->delete();
        DB::table('config.parametros')->insert(['clave' => 'cola.backoff_s', 'valor' => json_encode([-5, 'x', 0])]);

        $this->assertSame(600, $this->cola->esperaReintento(1));
    }

    public function test_modo_desconocido_se_trata_como_dry_run(): void
    {
        config(['plataforma.whatsapp_mode' => 'produccion']);

        $this->assertSame('dry_run', $this->cola->reclamar()['modo']);
    }

    public function test_envio_real_con_backend_en_dry_run_genera_alerta(): void
    {
        $id = $this->encolar($this->persona, $this->identidad);
        $this->cola->reclamar();

        $this->cola->registrarResultado($id, 'enviado', 1, 'XYZ');

        $this->assertTrue(DB::table('core.error_log')->where('detalle_origen', 'cola.modo_inconsistente')->exists());
    }
}
