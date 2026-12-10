<?php

namespace Tests\Feature;

use App\Dominio\IA\ServicioPresupuesto;
use App\Dominio\Mantenimiento\ServicioMantenimiento;
use App\Dominio\Notificaciones\ServicioNotificaciones;
use App\Dominio\Parametros\ServicioParametros;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\EscenarioSalida;
use Tests\TestCase;

/** Tareas de presupuesto de la IA (RN-9.5) y de mantenimiento y retención (ADR-021). */
class MantenimientoTest extends TestCase
{
    use DatabaseTransactions, EscenarioSalida;

    private int $admin;

    private ServicioParametros $p;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();   // 2026-11-28 09:30 Lima
        $this->p = app(ServicioParametros::class);
        $this->admin = $this->crearPersona(['nombre' => 'Admin Alertas']);
        $this->asignarRol($this->admin, 'ADMIN');
        $this->crearIdentidad($this->admin);
        DB::table('notif.suscripciones')->insert(['persona_id' => $this->admin, 'tipo_codigo' => 'sistema.alerta', 'fundo_id' => null]);
    }

    private function reloj(string $cuando): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($cuando, 'America/Lima'));
        Carbon::setTestNow(CarbonImmutable::now());
    }

    private function gasto(string $cuando, float $costo): void
    {
        DB::table('ia.llamadas')->insert([
            'proposito' => 'interpretar', 'modo' => 'live', 'modelo' => 'claude-haiku-5-5', 'prompt_version' => 'v2',
            'schema_version' => 'v2', 'input_hash' => bin2hex(random_bytes(8)), 'valido' => true, 'costo_usd' => $costo,
            'input_tokens' => 300, 'output_tokens' => 100, 'estado' => 'procesada',
            'created_at' => CarbonImmutable::parse($cuando, 'America/Lima')->toIso8601String()]);
    }

    /** @return list<string> referencias de las alertas encoladas al administrador */
    private function alertas(): array
    {
        return $this->bandeja($this->admin)->where('tipo_codigo', 'sistema.alerta')->pluck('referencia')->values()->all();
    }

    private function iaActiva(): bool
    {
        return (bool) $this->p->valor('automatizacion.ia.activa');
    }

    public function test_presupuesto_alerta_una_vez_por_umbral_y_apaga_al_tope(): void
    {
        $t = app(ServicioPresupuesto::class);
        $r = $t->ejecutar();
        $this->assertSame('ok', $r['estado']);
        $this->assertSame([], $r['resumen']['alertas']);

        $this->gasto('2026-11-03 10:00', 9.0);
        $this->gasto('2026-11-20 10:00', 7.0);            // 16 de 20 = 80 %
        $this->gasto('2026-10-30 10:00', 50.0);           // otro mes: no cuenta
        $r = $t->ejecutar();
        $this->assertEquals(80.0, $r['resumen']['pct_mes']);
        $this->assertSame(['mes:50', 'mes:80'], $r['resumen']['alertas']);
        $this->assertSame([], $t->ejecutar()['resumen']['alertas'], 'no se repiten');
        $this->assertTrue($this->iaActiva());

        $this->gasto('2026-11-27 10:00', 4.0);            // 20 de 20
        $r = $t->ejecutar();
        $this->assertSame(['mes:100'], $r['resumen']['alertas']);
        $this->assertSame('2026-11', $r['resumen']['apagada']);
        $this->assertFalse($this->iaActiva());
        $this->assertNull($t->ejecutar()['resumen']['apagada'], 'ya estaba apagada');
        $this->assertEqualsCanonicalizing(['ia:presupuesto:2026-11:50', 'ia:presupuesto:2026-11:80', 'ia:presupuesto:2026-11:100'], $this->alertas());
        $this->assertTrue(DB::table('core.audit_log')->where('accion', 'parametro.cambiar')->where('canal', 'sistema')->exists());

        // mes nuevo: se reactiva sola (la apagó la tarea y nadie la tocó)
        $this->reloj('2026-12-01 00:05');
        $r = $t->ejecutar();
        $this->assertTrue($r['resumen']['reactivada']);
        $this->assertTrue($this->iaActiva());
        $this->assertContains('ia:reactivada:2026-12', $this->alertas());
        $this->assertFalse($t->ejecutar()['resumen']['reactivada']);
    }

    public function test_presupuesto_respeta_un_apagado_manual_y_la_opcion_de_no_reactivar(): void
    {
        $t = app(ServicioPresupuesto::class);
        $this->gasto('2026-11-10 10:00', 25.0);
        $t->ejecutar();
        $this->assertFalse($this->iaActiva());
        $this->p->guardar('automatizacion.ia.activa', false, [], $this->admin);   // alguien la confirma a mano

        $this->reloj('2026-12-01 00:05');
        $this->assertFalse($t->ejecutar()['resumen']['reactivada']);
        $this->assertFalse($this->iaActiva());

        // sin el cambio manual, pero con ia.reactivar_cada_mes = false
        $this->p->guardar('automatizacion.ia.activa', true, [], $this->admin);
        $this->gasto('2026-12-05 10:00', 30.0);
        $this->reloj('2026-12-05 11:00');
        $t->ejecutar();
        $this->p->guardar('ia.reactivar_cada_mes', false, [], $this->admin);
        $this->reloj('2027-01-01 00:05');
        $this->assertFalse($t->ejecutar()['resumen']['reactivada']);
    }

    public function test_presupuesto_tope_cero_y_apagado_manual_previo(): void
    {
        $this->p->guardar('automatizacion.ia.activa', false, [], $this->admin);
        $this->p->guardar('ia.presupuesto.mensual_usd', 0, [], $this->admin);
        $r = app(ServicioPresupuesto::class)->ejecutar();
        $this->assertSame(['mes:50', 'mes:80', 'mes:100'], $r['resumen']['alertas'], 'tope 0 = tope alcanzado');
        $this->assertNull($r['resumen']['apagada'], 'ya estaba apagada a mano');
        $alerta = $this->bandeja($this->admin)->firstWhere('referencia', 'ia:presupuesto:2026-11:100');
        $this->assertStringContainsString('ya estaba apagada', $alerta->cuerpo);

        $this->reloj('2026-12-01 00:05');
        $this->assertFalse(app(ServicioPresupuesto::class)->ejecutar()['resumen']['reactivada']);
    }

    public function test_presupuesto_tope_diario_alerta_sin_apagar(): void
    {
        $this->gasto('2026-11-28 08:00', 1.2);   // tope diario 1
        $r = app(ServicioPresupuesto::class)->ejecutar();
        $this->assertSame(['dia'], $r['resumen']['alertas']);
        $this->assertTrue($this->iaActiva());
        $this->assertContains('ia:presupuesto_dia:2026-11-28', $this->alertas());
    }

    private function entrante(string $estado, string $recibido, array $extra = []): int
    {
        return (int) DB::table('core.inbound_messages')->insertGetId($extra + ['canal' => 'whatsapp', 'instancia' => 'bot-prueba',
            'provider_message_id' => 'M'.bin2hex(random_bytes(5)), 'remitente_tipo' => 'phone',
            'remitente_id' => $this->numeroRegistrador, 'tipo' => 'texto', 'texto' => 'Hola', 'enviado_en' => now(),
            'recibido_en' => CarbonImmutable::parse($recibido, 'America/Lima')->toIso8601String(), 'estado' => $estado,
            'persona_id' => $this->registrador, 'payload_crudo' => '{"event": "messages.upsert"}']);
    }

    public function test_mantenimiento_cierra_conversaciones_vencidas_con_aviso_una_sola_vez(): void
    {
        $m = $this->entrante('esperando_respuesta', '2026-11-28 08:50');
        $vencida = (int) DB::table('core.conversaciones')->insertGetId(['persona_id' => $this->registrador, 'tipo' => 'faltan_datos',
            'contexto' => '{}', 'pregunta' => '¿Cuál es la placa?', 'mensaje_id' => $m,
            'expira_en' => CarbonImmutable::parse('2026-11-28 09:20', 'America/Lima')->toIso8601String()]);

        $r = app(ServicioMantenimiento::class)->ejecutar();
        $this->assertSame(1, $r['resumen']['conversaciones_vencidas']);
        $this->assertSame('expirada', DB::table('core.conversaciones')->where('id', $vencida)->value('estado'));
        $aviso = $this->bandeja($this->registrador)->firstWhere('referencia', "conversacion:{$vencida}:expirada");
        $this->assertNotNull($aviso);
        $this->assertStringContainsString('venció', $aviso->cuerpo);
        $origen = DB::table('core.inbound_messages')->where('id', $m)->first();
        $this->assertSame('procesado', $origen->estado, 'el mensaje que abrió la conversación se cierra');
        $this->assertSame('expirada', json_decode($origen->resultado, true)['conversacion']);

        app(ServicioMantenimiento::class)->ejecutar();
        $this->assertSame(1, $this->bandeja($this->registrador)->where('referencia', "conversacion:{$vencida}:expirada")->count());
    }

    public function test_mantenimiento_marca_atascados_con_una_alerta(): void
    {
        $viejo = $this->entrante('recibido', '2026-11-28 08:00');
        $proc = $this->entrante('procesando', '2026-11-28 07:00');
        $reciente = $this->entrante('recibido', '2026-11-28 09:00');   // 30 min: aún puede terminar

        $r = app(ServicioMantenimiento::class)->ejecutar();
        $this->assertSame(2, $r['resumen']['atascados']);
        $this->assertSame('error', DB::table('core.inbound_messages')->where('id', $viejo)->value('estado'));
        $this->assertSame('atascado', json_decode(DB::table('core.inbound_messages')->where('id', $proc)->value('resultado'), true)['motivo']);
        $this->assertSame('recibido', DB::table('core.inbound_messages')->where('id', $reciente)->value('estado'));
        $this->assertSame(['mantenimiento:atascados:2026-11-28T09'], $this->alertas());

        // otro lote en la misma hora: se marca, pero sin otra alerta
        $this->entrante('recibido', '2026-11-28 08:10');
        $this->assertSame(1, app(ServicioMantenimiento::class)->ejecutar()['resumen']['atascados']);
        $this->assertCount(1, $this->alertas());
    }

    public function test_purgas_diarias_una_vez_desde_la_hora_y_corte_de_evolution(): void
    {
        $this->p->guardar('mantenimiento.hora', '10:00');
        $r = app(ServicioMantenimiento::class)->ejecutar();
        $this->assertArrayNotHasKey('evolution', $r, 'antes de la hora');
        $this->assertArrayNotHasKey('fecha_purga', $r['resumen']);

        // datos viejos y nuevos de cada tipo
        $crudoViejo = $this->entrante('procesado', '2026-08-01 10:00');
        $crudoNuevo = $this->entrante('procesado', '2026-11-20 10:00');
        $n = app(ServicioNotificaciones::class);
        $n->alActor('operacion.resultado', $this->registrador, null, 'p:viejo', ['resultado' => 'x', 'codigo_viaje' => '']);
        $n->alActor('operacion.resultado', $this->registrador, null, 'p:pend', ['resultado' => 'x', 'codigo_viaje' => '']);
        DB::table('notif.mensajes_salida')->where('referencia', 'p:viejo')->update(['estado' => 'simulado', 'created_at' => '2026-03-01T10:00:00-05:00']);
        DB::table('notif.mensajes_salida')->where('referencia', 'p:pend')->update(['created_at' => '2026-03-01T10:00:00-05:00']);
        $this->gasto('2025-10-01 10:00', 0.01);
        $this->gasto('2026-11-01 10:00', 0.01);
        DB::table('core.error_log')->insert(['origen' => 'backend', 'error' => 'viejo', 'created_at' => '2026-04-01T10:00:00-05:00']);

        $this->reloj('2026-11-28 10:05');
        $r = app(ServicioMantenimiento::class)->ejecutar();
        $this->assertSame('2026-11-28', $r['resumen']['fecha_purga']);
        $this->assertSame('2026-11-21T15:05:00Z', $r['evolution']['corte'], '7 días antes, en UTC');
        $this->assertSame(CarbonImmutable::parse('2026-11-21T15:05:00Z')->getTimestamp(), $r['evolution']['corte_epoch']);
        $this->assertSame(1, $r['resumen']['payload_crudo']);
        $this->assertNull(DB::table('core.inbound_messages')->where('id', $crudoViejo)->value('payload_crudo'));
        $this->assertSame('Hola', DB::table('core.inbound_messages')->where('id', $crudoViejo)->value('texto'), 'el mensaje se conserva');
        $this->assertNotNull(DB::table('core.inbound_messages')->where('id', $crudoNuevo)->value('payload_crudo'));
        $this->assertSame(1, $r['resumen']['cola']);
        $this->assertFalse(DB::table('notif.mensajes_salida')->where('referencia', 'p:viejo')->exists());
        $this->assertTrue(DB::table('notif.mensajes_salida')->where('referencia', 'p:pend')->exists(), 'un pendiente nunca se borra');
        $this->assertSame(1, $r['resumen']['ia_llamadas']);
        $this->assertSame(1, $r['resumen']['errores']);
        $this->assertSame(1, (int) DB::table('ia.llamadas')->count());

        $r = app(ServicioMantenimiento::class)->ejecutar();
        $this->assertArrayNotHasKey('evolution', $r, 'una sola vez por día');
        $this->assertArrayNotHasKey('fecha_purga', $r['resumen']);
    }

    private function evidencia(string $recibida, string $ruta): string
    {
        $m = $this->entrante('procesado', $recibida, ['tipo' => 'imagen']);

        return (string) DB::table('transporte.evidencias')->insertGetId(['persona_id' => $this->registrador, 'inbound_message_id' => $m,
            'archivo_ruta' => $ruta, 'mime' => 'image/png', 'bytes' => 10, 'sha256' => bin2hex(random_bytes(32)),
            'recibida_en' => CarbonImmutable::parse($recibida, 'America/Lima')->toIso8601String(), 'estado' => 'sin_asignar']);
    }

    private function borrarArbol(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    public function test_purga_de_fotos_por_retencion_conserva_la_evidencia(): void
    {
        $raiz = sys_get_temp_dir().'/ap-ret-'.bin2hex(random_bytes(4));   // carpeta propia: media/ y un archivo «fuera»
        $media = "{$raiz}/media";
        config(['plataforma.media_root' => $media]);
        try {
            $guardar = function (string $ruta) use ($media): string {
                @mkdir(dirname("{$media}/{$ruta}"), 0750, true);
                file_put_contents("{$media}/{$ruta}", 'png');

                return $ruta;
            };
            $vieja = $this->evidencia('2025-10-01 10:00', $guardar('evidencias/2025/10/a.png'));       // > 12 meses
            @mkdir("{$media}/evidencias/2025/09", 0750, true);
            $sinArchivo = $this->evidencia('2025-09-01 10:00', 'evidencias/2025/09/ya-no-esta.png');    // carpeta sí
            $sinCarpeta = $this->evidencia('2025-08-15 10:00', 'evidencias/2025/08/sin-carpeta.png');   // no comprobable
            $nueva = $this->evidencia('2026-11-01 10:00', $guardar('evidencias/2026/11/b.png'));
            $fuera = $this->evidencia('2025-08-01 10:00', '../fuera.png');                             // ruta inválida
            file_put_contents("{$raiz}/fuera.png", 'x');

            $r = app(ServicioMantenimiento::class)->ejecutar();
            $this->assertSame(2, $r['resumen']['fotos']);
            $this->assertFileDoesNotExist("{$media}/evidencias/2025/10/a.png");
            $this->assertDirectoryDoesNotExist("{$media}/evidencias/2025", 'carpetas vacías fuera');
            $this->assertDirectoryExists("{$media}/evidencias", 'evidencias/ nunca se quita');
            $this->assertFileExists("{$media}/evidencias/2026/11/b.png");
            $this->assertFileExists("{$raiz}/fuera.png", 'nunca se borra fuera del volumen');
            $purgada = fn (string $id) => DB::table('transporte.evidencias')->where('id', $id)->value('archivo_purgado_en');
            $this->assertNotNull($purgada($vieja));
            $this->assertNotNull($purgada($sinArchivo), 'ausente con su carpeta: se marca');
            $this->assertNull($purgada($sinCarpeta), 'sin carpeta no se puede afirmar que no esté');
            $this->assertNull($purgada($nueva));
            $this->assertNull($purgada($fuera));
            $this->assertSame('descartada', DB::table('transporte.evidencias')->where('id', $vieja)->value('estado'), 'sale de la bandeja');
            $this->assertTrue(DB::table('core.error_log')->where('detalle_origen', 'mantenimiento.fotos')->exists());
            $this->assertContains('mantenimiento:fotos:2026-11-28', $this->alertas());

            // volumen sin montar o MEDIA_ROOT equivocado (existe, pero sin evidencias/): no se marca nada (A1)
            config(['plataforma.media_root' => $raiz]);
            DB::table('core.tareas_ejecuciones')->where('tarea', 'mantenimiento')->delete();
            $this->assertSame(0, app(ServicioMantenimiento::class)->ejecutar()['resumen']['fotos']);
            $this->assertNull($purgada($sinCarpeta));
        } finally {
            $this->borrarArbol($raiz);
        }
    }

    public function test_mantenimiento_apagado_y_endpoints(): void
    {
        $h = ['Authorization' => "Bearer {$this->token}"];
        $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/tareas/presupuesto', [], $h)
            ->assertOk()->assertJsonPath('estado', 'ok');
        $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/tareas/mantenimiento', [], $h)
            ->assertOk()->assertJsonPath('estado', 'ok')->assertJsonStructure(['evolution' => ['corte', 'corte_epoch']]);
        $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/tareas/mantenimiento', [])->assertUnauthorized();

        $this->p->guardar('automatizacion.mantenimiento.activa', false);
        $this->assertSame(['estado' => 'omitida', 'motivo' => 'automatizacion_desactivada'], app(ServicioMantenimiento::class)->ejecutar());
    }
}
