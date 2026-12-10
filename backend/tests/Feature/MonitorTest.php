<?php

namespace Tests\Feature;

use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Reportes\ServicioConsolidado;
use App\Dominio\Reportes\ServicioMonitor;
use App\Filament\Pages\ConsumoIA;
use App\Filament\Pages\Sistema;
use App\Filament\Resources\Mensajes\Pages\ListarMensajes;
use App\Filament\Resources\MensajesRecibidos\Pages\ListarMensajesRecibidos;
use App\Filament\Resources\Viajes\Pages\ListarViajes;
use App\Filament\Widgets\ResumenOperacion;
use App\Models\MensajeSalida;
use App\Models\User;
use App\Models\Viaje;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\EscenarioSalida;
use Tests\TestCase;

/** Monitor y reportes (CA-M01–M07) con datos ficticios. Reloj fijo: 28/11/2026 09:30 (Lima). */
class MonitorTest extends TestCase
{
    use DatabaseTransactions, EscenarioSalida;

    private int $admin;

    private int $jefe;

    private int $gerente;

    private int $otroFundo;

    private int $otroDestino;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->otroFundo = $this->crearFundoCatalogo('LACOSTA', 'LAC');
        $this->otroDestino = (int) DB::table('transporte.destinos')->insertGetId(['codigo' => 'PACKING2', 'nombre' => 'Packing 2']);
        $this->admin = $this->crearPersona(['nombre' => 'Admin Prueba']);
        $this->asignarRol($this->admin, 'ADMIN');
        $this->crearIdentidad($this->admin);
        $this->jefe = $this->crearPersona(['nombre' => 'Jefe Prueba']);
        $this->asignarRol($this->jefe, 'JEFE_FUNDO', $this->fundo);
        $this->crearIdentidad($this->jefe);
        $this->gerente = $this->crearPersona(['nombre' => 'Gerente Prueba']);
        $this->asignarRol($this->gerente, 'GERENTE');
        $this->crearIdentidad($this->gerente);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function usuario(int $personaId): User
    {
        $u = new User(['name' => 'Usuario Prueba', 'email' => 'prueba'.bin2hex(random_bytes(4)).'@ejemplo.test', 'password' => 'clave-de-prueba-larga']);
        $u->persona_id = $personaId;
        $u->activo = true;
        $u->save();

        return $u;
    }

    private function reloj(string $momento): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($momento, 'America/Lima'));
        \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::now());
    }

    /** Viaje ficticio directo en la tabla (sin pasar por WhatsApp). */
    private function viaje(string $placa, string $conductor, string $salida, array $extra = []): Viaje
    {
        $normal = preg_replace('/[^A-Z0-9]/', '', strtoupper($placa));
        $vehiculo = DB::table('transporte.vehiculos')->where('placa', $normal)->value('id')
            ?? DB::table('transporte.vehiculos')->insertGetId(['placa' => $normal, 'placa_display' => $placa]);
        $cond = DB::table('transporte.conductores')->where('nombre', $conductor)->value('id')
            ?? DB::table('transporte.conductores')->insertGetId(['nombre' => $conductor, 'licencia' => 'Q'.random_int(10000000, 99999999)]);
        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('transporte.viajes')->insert(array_merge([
            'id' => $id, 'codigo' => 'T-'.bin2hex(random_bytes(4)), 'fundo_id' => $this->fundo, 'destino_id' => $this->destino,
            'vehiculo_id' => $vehiculo, 'conductor_id' => $cond, 'placa_informada' => $placa, 'conductor_informado' => $conductor,
            'fecha_salida' => CarbonImmutable::parse($salida, 'America/Lima')->toIso8601String(), 'estado' => 'EN_TRANSITO',
            'canal_origen' => 'panel', 'interpretado_por' => 'panel', 'contenido_hash' => bin2hex(random_bytes(16)),
            'registrado_por' => $this->registrador,
        ], $extra));

        return Viaje::find($id);
    }

    private function llegado(string $salida, int $minutos): array
    {
        $s = CarbonImmutable::parse($salida, 'America/Lima');

        return ['estado' => 'LLEGADA_CONFIRMADA', 'llegada_en' => $s->addMinutes($minutos)->toIso8601String(),
            'llegada_fuente' => 'foto', 'llegada_confiable' => true, 'cierre_motivo' => 'llegada',
            'cerrado_en' => $s->addMinutes($minutos)->toIso8601String()];
    }

    // ------------------------------------------------------------------ CA-M01 / CA-M02

    public function test_ca_m01_filtros_por_placa_conductor_fundo_destino_estado_y_fechas(): void
    {
        $a = $this->viaje('F9J-813', 'Jaime Ruiz', '2026-11-28 08:59');
        $b = $this->viaje('B67-908', 'Pedro Soto', '2026-11-27 07:10', ['destino_id' => $this->otroDestino] + $this->llegado('2026-11-27 07:10', 90));
        $c = $this->viaje('C11-222', 'Ana Díaz', '2026-11-20 06:00', ['fundo_id' => $this->otroFundo]);
        $this->actingAs($this->usuario($this->admin));

        $lista = fn () => Livewire::test(ListarViajes::class);
        $lista()->assertCanSeeTableRecords([$a, $b, $c]);
        $lista()->filterTable('placa', ['placa' => 'f9j813'])->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b, $c]);
        $lista()->filterTable('conductor', ['conductor' => 'soto'])->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a, $c]);
        $lista()->filterTable('fundo_id', $this->otroFundo)->assertCanSeeTableRecords([$c])->assertCanNotSeeTableRecords([$a, $b]);
        $lista()->filterTable('destino_id', $this->otroDestino)->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a, $c]);
        $lista()->filterTable('estado', 'LLEGADA_CONFIRMADA')->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a, $c]);
        $lista()->filterTable('fechas', ['desde' => '2026-11-27', 'hasta' => '2026-11-27'])
            ->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a, $c]);
        $lista()->filterTable('conductor', ['conductor' => '%'])->assertCanNotSeeTableRecords([$a, $b, $c]);   // comodín escapado

        // el jefe del fundo solo ve su fundo
        $this->flushSession();
        $this->actingAs($this->usuario($this->jefe));
        Livewire::test(ListarViajes::class)->assertCanSeeTableRecords([$a, $b])->assertCanNotSeeTableRecords([$c]);
    }

    public function test_ca_m01_filtros_en_menos_de_2_segundos_con_50000_viajes(): void
    {
        DB::statement("INSERT INTO transporte.vehiculos (placa, placa_display) SELECT 'Z'||lpad(g::text, 5, '0'), 'Z'||lpad(g::text, 5, '0') FROM generate_series(1, 500) g");
        DB::statement("INSERT INTO transporte.conductores (nombre, licencia) SELECT 'Conductor '||g, 'L'||lpad(g::text, 8, '0') FROM generate_series(1, 300) g");
        DB::statement(<<<'SQL'
            INSERT INTO transporte.viajes (codigo, fundo_id, destino_id, vehiculo_id, conductor_id, placa_informada,
                conductor_informado, fecha_salida, estado, llegada_en, llegada_fuente, cierre_motivo, canal_origen,
                interpretado_por, contenido_hash, registrado_por, total_jabas, total_parihuelas)
            SELECT 'M-'||g, CASE WHEN g % 2 = 0 THEN ?::bigint ELSE ?::bigint END, CASE WHEN g % 3 = 0 THEN ?::bigint ELSE ?::bigint END,
                   (SELECT min(id) FROM transporte.vehiculos WHERE placa LIKE 'Z%') + g % 500,
                   (SELECT min(id) FROM transporte.conductores WHERE nombre LIKE 'Conductor %') + g % 300,
                   'Z', 'C', timestamptz '2026-11-27 12:00-05' - make_interval(mins => g * 11),
                   'LLEGADA_CONFIRMADA', timestamptz '2026-11-27 13:30-05' - make_interval(mins => g * 11), 'foto', 'llegada',
                   'panel', 'panel', 'hash-'||g, ?::bigint, 400, 8
              FROM generate_series(1, 50000) g
            SQL, [$this->fundo, $this->otroFundo, $this->destino, $this->otroDestino, $this->registrador]);
        DB::statement('ANALYZE transporte.viajes');
        $this->assertGreaterThanOrEqual(50000, DB::table('transporte.viajes')->count());
        $this->actingAs($this->usuario($this->admin));

        foreach ([['placa', ['placa' => 'Z00123']], ['conductor', ['conductor' => 'Conductor 77']], ['fundo_id', $this->otroFundo],
                  ['destino_id', $this->destino], ['estado', 'LLEGADA_CONFIRMADA'],
                  ['fechas', ['desde' => '2026-03-01', 'hasta' => '2026-03-31']]] as [$filtro, $valor]) {
            $t = microtime(true);
            Livewire::test(ListarViajes::class)->filterTable($filtro, $valor)->assertOk();
            $this->assertLessThan(2.0, microtime(true) - $t, "Filtro {$filtro} tardó más de 2 s");
        }
    }

    public function test_ca_m02_pestanas_por_estado_con_conteos_correctos(): void
    {
        $abierto = $this->viaje('F9J-813', 'Jaime Ruiz', '2026-11-28 08:59');
        $pendiente = $this->viaje('B67-908', 'Pedro Soto', '2026-11-28 05:00', ['estado' => 'LLEGADA_PENDIENTE']);
        $llegado = $this->viaje('C11-222', 'Ana Díaz', '2026-11-27 06:00', $this->llegado('2026-11-27 06:00', 100));
        $this->viaje('D22-333', 'Luis Paz', '2026-11-26 06:00', ['estado' => 'CANCELADO', 'cierre_motivo' => 'cancelacion']);
        $this->viaje('E33-444', 'Eva Rey', '2026-11-26 07:00', ['estado' => 'CERRADO_AUTOMATICAMENTE', 'cierre_motivo' => 'tiempo_maximo']);
        $this->viaje('G44-555', 'Otro Fundo', '2026-11-26 07:00', ['fundo_id' => $this->otroFundo]);   // no visible al jefe
        $this->flushSession();
        $this->actingAs($this->usuario($this->jefe));

        $pagina = Livewire::test(ListarViajes::class);
        $tabs = $pagina->instance()->getTabs();
        $badges = array_map(fn ($t) => (int) $t->getBadge(), $tabs);
        $this->assertSame(['todos' => 5, 'EN_TRANSITO' => 1, 'LLEGADA_PENDIENTE' => 1, 'LLEGADA_CONFIRMADA' => 1,
            'CERRADO_AUTOMATICAMENTE' => 1, 'CANCELADO' => 1], $badges);
        $pagina->set('activeTab', 'LLEGADA_PENDIENTE')->assertCanSeeTableRecords([$pendiente])
            ->assertCanNotSeeTableRecords([$abierto, $llegado]);
    }

    public function test_exportacion_csv_del_resultado_filtrado_queda_auditada(): void
    {
        $this->viaje('F9J-813', 'Jaime Ruiz', '2026-11-28 08:59');
        $this->viaje('B67-908', '=HYPERLINK("x")', '2026-11-27 07:10');
        $this->actingAs($this->usuario($this->admin));

        Livewire::test(ListarViajes::class)->filterTable('placa', ['placa' => 'B67'])
            ->callAction('exportar')->assertFileDownloaded('viajes-20261128-093000.csv');
        $a = DB::table('core.audit_log')->where('accion', 'viajes.exportar')->first();
        $this->assertSame(1, json_decode($a->despues, true)['filas']);
        $this->assertSame("'=HYPERLINK(\"x\")", ListarViajes::celda('=HYPERLINK("x")'));
        $this->assertSame(["'-1+1", 'F9J-813'], [ListarViajes::celda('-1+1'), ListarViajes::celda('F9J-813')]);
    }

    // ------------------------------------------------------------------ CA-M03

    public function test_ca_m03_mensajeria_por_estado_reintentar_y_cancelar_auditados(): void
    {
        $idAdmin = (int) DB::table('iam.identidades')->where('persona_id', $this->admin)->value('id');
        $pend = $this->encolar($this->admin, $idAdmin);
        $env = $this->encolar($this->admin, $idAdmin, true, ['estado' => 'enviado']);
        $sim = $this->encolar($this->admin, $idAdmin, true, ['estado' => 'simulado']);
        $fal = $this->encolar($this->admin, $idAdmin, true, ['estado' => 'fallido', 'intentos' => 4, 'ultimo_error' => 'timeout']);
        $inc = $this->encolar($this->admin, $idAdmin, true, ['estado' => 'incierto', 'intentos' => 1]);
        $this->actingAs($this->usuario($this->admin));

        $p = Livewire::test(ListarMensajes::class);
        $badges = array_map(fn ($t) => (int) $t->getBadge(), $p->instance()->getTabs());
        $this->assertSame(['todos' => 5, 'pendientes' => 1, 'reintentar' => 0, 'enviados' => 1, 'simulados' => 1,
            'fallidos' => 1, 'inciertos' => 1, 'cancelados' => 0], $badges);
        $p->set('activeTab', 'fallidos')->assertCanSeeTableRecords([MensajeSalida::find($fal)])
            ->assertCanNotSeeTableRecords([MensajeSalida::find($pend)]);

        Livewire::test(ListarMensajes::class)
            ->assertTableActionHidden('reintentar', $env)->assertTableActionHidden('cancelar', $env)
            ->assertTableActionHidden('reintentar', $sim)->assertTableActionHidden('cancelar', $sim)
            ->callTableAction('reintentar', $fal)->assertNotified('Mensaje devuelto a la cola')
            ->callTableAction('cancelar', $inc)->assertNotified('Mensaje cancelado');
        $f = DB::table('notif.mensajes_salida')->where('id', $fal)->first();
        $this->assertSame(['pendiente', 4], [$f->estado, (int) $f->intentos]);   // los intentos no se reinician
        $this->assertGreaterThan(4, (int) $f->max_intentos);
        $this->assertSame('cancelado', DB::table('notif.mensajes_salida')->where('id', $inc)->value('estado'));
        $this->assertSame(['mensaje.cancelar', 'mensaje.reintentar'], DB::table('core.audit_log')
            ->whereIn('accion', ['mensaje.reintentar', 'mensaje.cancelar'])->orderBy('accion')->pluck('accion')->all());

        // un cambio de estado entre la carga y el clic no se aplica (enviado ya no se cancela)
        $this->expectException(\App\Dominio\DatosInvalidos::class);
        app(\App\Dominio\Cola\ServicioCola::class)->cancelarManual($env, $this->admin);
    }

    public function test_qa_m1_el_resultado_tardio_del_envio_anterior_no_se_aplica_al_reintento(): void
    {
        $idAdmin = (int) DB::table('iam.identidades')->where('persona_id', $this->admin)->value('id');
        $inc = $this->encolar($this->admin, $idAdmin, true, ['estado' => 'incierto', 'intentos' => 1]);
        $cola = app(\App\Dominio\Cola\ServicioCola::class);
        $cola->reintentarManual($inc, $this->admin);
        $reclamado = collect($cola->reclamar()['mensajes'])->firstWhere('id', $inc);
        $this->assertSame(2, (int) $reclamado['intento']);
        $this->assertFalse($cola->registrarResultado($inc, 'error_permanente', 1, null, 'tarde')['aceptado']);
        $this->assertTrue($cola->registrarResultado($inc, 'simulado', 2)['aceptado']);
        $this->assertSame('simulado', DB::table('notif.mensajes_salida')->where('id', $inc)->value('estado'));
    }

    public function test_qa_m2_un_cancelado_no_se_reintenta_y_el_horario_se_respeta(): void
    {
        $idAdmin = (int) DB::table('iam.identidades')->where('persona_id', $this->admin)->value('id');
        $can = $this->encolar($this->admin, $idAdmin, true, ['estado' => 'cancelado']);
        $cola = app(\App\Dominio\Cola\ServicioCola::class);
        try {
            $cola->reintentarManual($can, $this->admin);
            $this->fail('Un cancelado no debe reintentarse');
        } catch (\App\Dominio\DatosInvalidos) {
        }
        // tipo con horario (consolidado) reintentado a las 22:00 → inicio del horario siguiente
        $this->reloj('2026-11-28 22:00');
        $fal = $this->encolar($this->admin, $idAdmin, true, ['estado' => 'fallido', 'tipo_codigo' => 'reporte.consolidado']);
        $cola->reintentarManual($fal, $this->admin);
        $prog = DB::table('notif.mensajes_salida')->where('id', $fal)->value('programado_para');
        $this->assertSame('2026-11-29 06:00', CarbonImmutable::parse($prog)->setTimezone('America/Lima')->format('Y-m-d H:i'));
    }

    public function test_qa_m3_el_texto_del_mensaje_solo_con_panel_cola_y_auditado(): void
    {
        $idAdmin = (int) DB::table('iam.identidades')->where('persona_id', $this->admin)->value('id');
        $m = $this->encolar($this->admin, $idAdmin, true, ['cuerpo' => 'Licencia: Q12345678']);
        $this->actingAs($this->usuario($this->gerente));
        Livewire::test(ListarMensajes::class)->assertTableActionHidden('ver', $m)->assertDontSee('Q12345678');
        $this->flushSession();
        $this->actingAs($this->usuario($this->admin));
        Livewire::test(ListarMensajes::class)->mountTableAction('ver', $m)->assertMountedActionModalSee('Q12345678');
        $this->assertSame(1, DB::table('core.audit_log')->where('accion', 'mensaje.ver')->count());
    }

    public function test_qa_b9_exportar_exige_panel_monitor_sobre_el_fundo(): void
    {
        $this->viaje('F9J-813', 'Jaime Ruiz', '2026-11-28 08:59');
        $lector = $this->crearPersona(['nombre' => 'Lector Prueba']);
        $this->asignarRol($lector, 'GERENTE');
        $this->permisoExplicito($lector, 'panel.monitor', 'denegar');
        $this->actingAs($this->usuario($lector));
        Livewire::test(ListarViajes::class)->assertActionHidden('exportar');
        $this->flushSession();
        $this->actingAs($this->usuario($this->jefe));
        Livewire::test(ListarViajes::class)->assertActionVisible('exportar');
    }

    public function test_qa_b8_sistema_oculta_numeros_largos_en_errores(): void
    {
        DB::table('core.error_log')->insert(['origen' => 'n8n', 'error' => 'Fallo al enviar a 51900000012@s.whatsapp.net']);
        $this->assertSame('Fallo al enviar a •••@s.whatsapp.net', app(ServicioMonitor::class)->sistema()['errores'][0]['error']);
    }

    public function test_ca_m03_permisos_de_mensajeria(): void
    {
        $idAdmin = (int) DB::table('iam.identidades')->where('persona_id', $this->admin)->value('id');
        $fal = $this->encolar($this->admin, $idAdmin, true, ['estado' => 'fallido']);

        // gerente: monitor global sin panel.cola → ve la cola pero no reintenta
        $this->actingAs($this->usuario($this->gerente));
        Livewire::test(ListarMensajes::class)->assertCanSeeTableRecords([MensajeSalida::find($fal)])
            ->assertTableActionHidden('reintentar', $fal);
        Livewire::test(ListarMensajesRecibidos::class)->assertOk();

        // jefe de fundo: monitor solo de su fundo → sin acceso a la cola ni a los mensajes recibidos
        $this->flushSession();
        $this->actingAs($this->usuario($this->jefe));
        $this->get('/mensajeria')->assertForbidden();
        $this->get('/mensajes-recibidos')->assertForbidden();
    }

    public function test_ca_m03_mensajes_recibidos_con_su_resultado_sin_telefonos(): void
    {
        $this->enviar(self::MENSAJE_EJEMPLO)->assertOk();
        $this->serverVariables = [];
        $this->actingAs($this->usuario($this->admin));
        $this->get('/mensajes-recibidos')->assertOk()->assertSee('Registrador Prueba')->assertSee('Procesado')
            ->assertDontSee($this->numeroRegistrador);
    }

    // ------------------------------------------------------------------ CA-M04

    public function test_ca_m04_consumo_de_ia_del_dia_y_del_mes_frente_a_los_topes(): void
    {
        $llamada = fn (string $cuando, float $costo, bool $valido) => DB::table('ia.llamadas')->insert([
            'proposito' => 'interpretar', 'modo' => 'mock', 'modelo' => 'claude-haiku-5-5', 'prompt_version' => 'v2',
            'schema_version' => 'v2', 'input_hash' => bin2hex(random_bytes(8)), 'valido' => $valido, 'costo_usd' => $costo,
            'input_tokens' => 300, 'output_tokens' => 100, 'cache_read_tokens' => 900, 'estado' => 'procesada',
            'created_at' => CarbonImmutable::parse($cuando, 'America/Lima')->toIso8601String()]);
        $llamada('2026-11-28 08:00', 0.25, true);
        $llamada('2026-11-28 09:00', 0.55, false);
        $llamada('2026-11-10 09:00', 3.20, true);
        $llamada('2026-10-31 23:00', 9.99, true);   // mes anterior: no cuenta
        app(ServicioParametros::class)->guardar('ia.presupuesto.diario_usd', 1);

        $ia = app(ServicioMonitor::class)->consumoIA();
        $this->assertSame([2, 0.8, 1.0, 80.0, 50.0, 75.0], [$ia['dia']['llamadas'], $ia['dia']['costo_usd'],
            $ia['dia']['tope_usd'], $ia['dia']['uso_pct'], $ia['dia']['validez_pct'], $ia['dia']['cache_pct']]);
        $this->assertSame([3, 4.0, 20.0, 20.0], [$ia['mes']['llamadas'], $ia['mes']['costo_usd'], $ia['mes']['tope_usd'], $ia['mes']['uso_pct']]);

        $this->actingAs($this->usuario($this->gerente));
        $this->get(ConsumoIA::getUrl())->assertOk()->assertSee('USD 0,8000')->assertSee('80,0 %');
        $this->flushSession();
        $this->actingAs($this->usuario($this->jefe));
        $this->get(ConsumoIA::getUrl())->assertForbidden();
    }

    // ------------------------------------------------------------------ CA-M05

    public function test_ca_m05_estado_de_servicios_y_ultima_ejecucion_de_cada_tarea(): void
    {
        config(['plataforma.salud.n8n' => 'http://n8n.prueba/healthz', 'plataforma.salud.evolution' => 'http://evolution.prueba/']);
        Http::fake(['n8n.prueba/*' => Http::response(['status' => 'ok']),
            'evolution.prueba/*' => fn () => throw new ConnectionException('sin conexión')]);
        DB::table('core.tareas_ejecuciones')->insert([
            ['tarea' => 'seguimiento', 'estado' => 'ok', 'iniciada_en' => DB::raw("now() - interval '10 minutes'"), 'resumen' => '{"cierres":1}'],
            ['tarea' => 'seguimiento', 'estado' => 'error', 'iniciada_en' => DB::raw("now() - interval '5 minutes'"), 'resumen' => '{"error":"x"}'],
        ]);
        DB::table('core.error_log')->insert(['origen' => 'backend', 'detalle_origen' => 'prueba', 'error' => 'Error ficticio de prueba']);

        $s = app(ServicioMonitor::class)->sistema();
        $this->assertSame(['ok', 'ok', 'error'], array_column($s['servicios'], 'estado'));
        $seg = collect($s['tareas'])->firstWhere('tarea', 'seguimiento');
        $this->assertSame('error', $seg['estado']);
        $this->assertNotNull($seg['ultima_ok']);
        $this->assertNull(collect($s['tareas'])->firstWhere('tarea', 'consolidado')['estado']);
        $this->assertSame('Error ficticio de prueba', $s['errores'][0]['error']);
        $this->assertTrue(app(ServicioMonitor::class)->programadorActivo());

        $this->actingAs($this->usuario($this->admin));
        $this->get(Sistema::getUrl())->assertOk()->assertSee('Seguimiento (cada 5 min)')->assertSee('Error ficticio de prueba');
        $this->flushSession();
        $this->actingAs($this->usuario($this->jefe));
        $this->get(Sistema::getUrl())->assertForbidden();
    }

    public function test_sin_tareas_recientes_n8n_aparece_degradado(): void
    {
        config(['plataforma.salud.n8n' => 'http://n8n.prueba/healthz']);
        Http::fake(['n8n.prueba/*' => Http::response('ok')]);
        $this->assertFalse(app(ServicioMonitor::class)->programadorActivo());
        $this->assertSame('degradado', app(ServicioMonitor::class)->sistema()['servicios'][1]['estado']);
    }

    public function test_inicio_muestra_las_tarjetas_segun_permisos(): void
    {
        $this->viaje('F9J-813', 'Jaime Ruiz', '2026-11-28 05:00', ['estado' => 'LLEGADA_PENDIENTE']);
        $this->actingAs($this->usuario($this->admin));
        Livewire::test(ResumenOperacion::class)->assertSee('Pendientes de foto')->assertSee('Mensajes con error')
            ->assertSee('Gasto de IA del mes')->assertSee('Tareas programadas');
        $this->flushSession();
        $this->actingAs($this->usuario($this->jefe));
        Livewire::test(ResumenOperacion::class)->assertSee('Pendientes de foto')->assertDontSee('Mensajes con error')
            ->assertDontSee('Gasto de IA del mes');
    }

    // ------------------------------------------------------------------ CA-M06

    public function test_ca_m06_consolidado_a_la_hora_configurada_una_sola_vez_por_dia(): void
    {
        $this->suscribir($this->gerente, null);              // todos los fundos
        $this->suscribir($this->jefe, $this->fundo);         // solo su fundo
        $this->viaje('F9J-813', 'Jaime Ruiz', '2026-11-28 08:59', ['total_jabas' => 500, 'total_parihuelas' => 10] + $this->llegado('2026-11-28 08:59', 103));
        $this->viaje('B67-908', 'Pedro Soto', '2026-11-28 10:00', ['fundo_id' => $this->otroFundo, 'total_jabas' => 300, 'total_parihuelas' => 6]);
        $this->viaje('C11-222', 'Ana Díaz', '2026-11-28 11:00', ['estado' => 'CANCELADO', 'cierre_motivo' => 'cancelacion', 'total_jabas' => 999]);
        $this->viaje('D22-333', 'Luis Paz', '2026-11-27 11:00', ['total_jabas' => 777]);   // otro día
        $c = app(ServicioConsolidado::class);

        $this->assertSame(['estado' => 'omitida', 'motivo' => 'automatizacion_desactivada'], $c->ejecutar());
        app(ServicioParametros::class)->guardar('automatizacion.consolidado.activa', true);
        app(ServicioParametros::class)->guardar('consolidado.hora', '20:00');
        $this->reloj('2026-11-28 19:55');
        $this->assertSame('antes_de_la_hora', $c->ejecutar()['motivo']);

        $this->reloj('2026-11-28 20:05');
        $r = $this->withServerVariables(['AP_VHOST' => 'interno'])
            ->postJson('/interno/tareas/consolidado', [], ['Authorization' => "Bearer {$this->token}"])->assertOk()->json();
        $this->assertSame(['estado' => 'ok', 'resumen' => ['fecha' => '2026-11-28', 'destinatarios' => 2, 'mensajes' => 2, 'fallidos' => 0]], $r);

        $gerente = $this->bandeja($this->gerente)->firstWhere('tipo_codigo', 'reporte.consolidado');
        $this->assertSame('consolidado:2026-11-28:todos', $gerente->referencia);
        $this->assertStringContainsString('CONSOLIDADO DEL 28/11/2026', $gerente->cuerpo);
        $this->assertStringContainsString('Viajes: 2 · 📊 Jabas: 800 · Parihuelas: 16', $gerente->cuerpo);
        $this->assertStringContainsString('• LACOSTA: 1 viajes · 300 jabas', $gerente->cuerpo);
        $jefe = $this->bandeja($this->jefe)->firstWhere('tipo_codigo', 'reporte.consolidado');
        $this->assertSame('consolidado:2026-11-28:PROCOM', $jefe->referencia);
        $this->assertStringContainsString('Viajes: 1 · 📊 Jabas: 500', $jefe->cuerpo);
        $this->assertStringNotContainsString('LACOSTA', $jefe->cuerpo);

        $this->reloj('2026-11-28 20:10');
        $this->assertSame('ya_enviado', $c->ejecutar()['motivo']);
        $this->reloj('2026-11-28 23:55');
        $this->assertSame('ya_enviado', $c->ejecutar()['motivo']);
        $this->assertSame(2, DB::table('notif.mensajes_salida')->where('tipo_codigo', 'reporte.consolidado')->count());
        $this->assertSame(1, DB::table('core.tareas_ejecuciones')->where('tarea', 'consolidado')->count());

        $this->reloj('2026-11-29 20:00');   // día siguiente: uno nuevo
        $this->assertSame('ok', $c->ejecutar()['estado']);
        $this->assertSame(4, DB::table('notif.mensajes_salida')->where('tipo_codigo', 'reporte.consolidado')->count());
    }

    public function test_qa_m4_un_destinatario_con_error_no_deja_sin_consolidado_al_resto(): void
    {
        $this->suscribir($this->gerente, null);
        $this->suscribir($this->jefe, $this->fundo);
        app(ServicioParametros::class)->guardar('automatizacion.consolidado.activa', true);
        $this->reloj('2026-11-28 20:05');
        $notif = \Mockery::mock(\App\Dominio\Notificaciones\ServicioNotificaciones::class);
        $notif->shouldReceive('alActor')->andReturnUsing(function (string $tipo, int $persona) {
            if ($persona === $this->gerente) {
                throw new \RuntimeException('plantilla rota');
            }

            return true;
        });
        $this->app->instance(\App\Dominio\Notificaciones\ServicioNotificaciones::class, $notif);
        $r = app(ServicioConsolidado::class)->ejecutar();
        $this->assertSame(['estado' => 'ok', 'resumen' => ['fecha' => '2026-11-28', 'destinatarios' => 1, 'mensajes' => 1, 'fallidos' => 1]], $r);
        $this->assertSame(1, DB::table('core.error_log')->where('detalle_origen', 'consolidado')->count());
    }

    private function suscribir(int $persona, ?int $fundo): void
    {
        DB::table('notif.suscripciones')->insert(['persona_id' => $persona, 'tipo_codigo' => 'reporte.consolidado', 'fundo_id' => $fundo]);
    }

    // ------------------------------------------------------------------ CA-M07

    public function test_ca_m07_reporting_viaje_lotes_con_la_forma_del_excel_y_bi_reader_solo_reporting(): void
    {
        $this->enviar(self::MENSAJE_EJEMPLO)->assertOk();
        $filas = DB::table('reporting.viaje_lotes')->where('placa', 'F9J-813')->orderBy('lote')->get();
        $this->assertCount(2, $filas);   // una fila por lote
        $this->assertSame(['codigo', 'fecha', 'fundo', 'lote', 'variedad', 'jabas', 'parihuelas', 'placa', 'conductor', 'marca',
            'destino', 'salida', 'llegada', 'estado', 'ganchos', 'cobertores', 'numero_viaje_dia'], array_keys((array) $filas[0]));
        $this->assertSame(['H5', 'AUTUMN CRISP', 400, 8, 'PROCOM', 'SAFCO', '2026-11-28'],
            [$filas[0]->lote, $filas[0]->variedad, (int) $filas[0]->jabas, (int) $filas[0]->parihuelas, $filas[0]->fundo,
                $filas[0]->destino, (string) $filas[0]->fecha]);

        $priv = fn (string $tabla) => DB::selectOne("SELECT has_table_privilege('bi_reader', ?, 'SELECT') AS p", [$tabla])->p;
        $this->assertTrue($priv('reporting.viaje_lotes'));
        $this->assertTrue($priv('reporting.viajes'));
        $this->assertTrue($priv('reporting.consolidado_diario'));
        $this->assertFalse($priv('transporte.viajes'));
        $this->assertFalse($priv('iam.identidades'));
        $columnas = DB::table('information_schema.columns')->where('table_schema', 'reporting')->pluck('column_name')->all();
        foreach (['telefono', 'identificador', 'licencia', 'remitente_id'] as $sensible) {
            $this->assertNotContains($sensible, $columnas);
        }
    }
}
