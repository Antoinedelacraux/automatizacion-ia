<?php

namespace Tests\Feature;

use App\Filament\Resources\Viajes\Pages\CorregirViaje;
use App\Models\User;
use App\Models\Viaje;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\EscenarioLlegada;
use Tests\TestCase;

/** Llegadas con fotos (CA-L01–L10) con datos ficticios, sin IA y con envíos simulados. Salida base: 28/11/2026 08:59. */
class LlegadasTest extends TestCase
{
    use DatabaseTransactions, EscenarioLlegada;

    private int $jefe;

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararLlegadas();
        $this->jefe = $this->crearPersona(['nombre' => 'Jefe Prueba']);
        $this->asignarRol($this->jefe, 'JEFE_FUNDO', $this->fundo);
        $this->crearIdentidad($this->jefe);
        $this->suscribir($this->jefe, ['viaje.llegada']);
        $this->admin = $this->crearPersona(['nombre' => 'Admin Prueba']);
        $this->asignarRol($this->admin, 'ADMIN');
        $this->crearIdentidad($this->admin);
        $this->suscribir($this->admin, ['sistema.alerta']);
    }

    protected function tearDown(): void
    {
        $this->limpiarMedia();
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function fila(string $id): object
    {
        return DB::table('transporte.viajes')->where('id', $id)->first();
    }

    private function tipos(int $persona): array
    {
        return $this->bandeja($persona)->pluck('tipo_codigo')->all();
    }

    private function usuario(int $personaId): User
    {
        $u = new User(['name' => 'Usuario Prueba', 'email' => 'prueba'.bin2hex(random_bytes(4)).'@ejemplo.test', 'password' => 'clave-de-prueba-larga']);
        $u->persona_id = $personaId;
        $u->activo = true;
        $u->save();

        return $u;
    }

    public function test_ca_l01_foto_con_un_viaje_confirma_la_llegada(): void
    {
        $v = $this->salida();
        $this->foto('2026-11-28 10:42')->assertOk()
            ->assertJson(['estado' => 'asociada', 'viaje' => ['codigo' => $v->codigo], 'tiempo_traslado_min' => 103]);

        $f = $this->fila($v->id);
        $this->assertSame('LLEGADA_CONFIRMADA', $f->estado);
        $this->assertSame('2026-11-28 10:42', CarbonImmutable::parse($f->llegada_en)->setTimezone('America/Lima')->format('Y-m-d H:i'));
        $this->assertSame(['foto', true, 103, null], [$f->llegada_fuente, $f->llegada_confiable, (int) $f->tiempo_traslado_min, $f->proximo_seguimiento_en]);
        $this->assertContains('llegada.acuse', $this->tipos($this->conductor));
        $acuse = $this->bandeja($this->conductor)->firstWhere('tipo_codigo', 'llegada.acuse');
        $this->assertStringContainsString('1:43', $acuse->cuerpo);
        $this->assertSame(['viaje.llegada'], $this->tipos($this->jefe));
        $this->assertSame('LLEGADA', DB::table('transporte.viaje_historial')->where('viaje_id', $v->id)->orderByDesc('id')->value('accion'));
    }

    public function test_ca_l01_recepcion_con_retraso_deja_la_hora_como_no_confiable(): void
    {
        $v = $this->salida();
        $this->reloj('2026-11-28 10:42');
        $m = $this->imagen('2026-11-28 10:20')->assertJson(['accion' => 'descargar_medio']);
        $this->subir((int) $m['inbound_message_id'])->assertJson(['estado' => 'asociada']);
        $f = $this->fila($v->id);
        $this->assertFalse($f->llegada_confiable);
        $this->assertSame(81, (int) $f->tiempo_traslado_min);   // hora de envío, no de recepción
    }

    public function test_ca_l02_con_dos_viajes_pregunta_y_asocia_al_responder(): void
    {
        $temprano = $this->salida('B67-908', '07:10');
        $tarde = $this->salida();
        $this->foto('2026-11-28 10:42')->assertJson(['estado' => 'pendiente_eleccion']);
        $this->assertSame(['EN_TRANSITO', 'EN_TRANSITO'], [$this->fila($temprano->id)->estado, $this->fila($tarde->id)->estado]);
        $pregunta = $this->bandeja($this->conductor)->first();
        $this->assertSame('conversacion.pregunta', $pregunta->tipo_codigo);
        $this->assertStringContainsString('B67-908', $pregunta->cuerpo);

        // otra foto mientras espera: se suma a la misma pregunta
        $this->foto('2026-11-28 10:44')->assertJson(['estado' => 'pendiente_eleccion']);
        $this->assertSame(1, DB::table('core.conversaciones')->where('estado', 'abierta')->count());

        $this->enviar('9', null, $this->numeroConductor)->assertJson(['motivo' => 'opcion_invalida']);
        $this->enviar('2', null, $this->numeroConductor)->assertJson(['motivo' => 'llegada_confirmada']);
        $this->assertSame('LLEGADA_CONFIRMADA', $this->fila($temprano->id)->estado);
        $this->assertSame('EN_TRANSITO', $this->fila($tarde->id)->estado);
        $this->assertSame(212, (int) $this->fila($temprano->id)->tiempo_traslado_min);   // hora de la primera foto
        $this->assertSame(2, DB::table('transporte.evidencias')->where('viaje_id', $temprano->id)->where('estado', 'asociada')->count());
    }

    public function test_ca_l02_un_texto_que_no_es_opcion_deja_las_fotos_sin_asignar(): void
    {
        $this->salida('B67-908', '07:10');
        $this->salida();
        $this->foto('2026-11-28 10:42')->assertJson(['estado' => 'pendiente_eleccion']);
        $this->enviar('hola', null, $this->numeroConductor);
        $this->assertSame('sin_asignar', DB::table('transporte.evidencias')->value('estado'));
        $this->assertSame(0, DB::table('core.conversaciones')->where('estado', 'abierta')->count());
    }

    public function test_ca_l03_tras_un_cierre_automatico_la_foto_es_tardia(): void
    {
        $v = $this->salida();
        DB::table('transporte.viajes')->where('id', $v->id)->update(['estado' => 'CERRADO_AUTOMATICAMENTE',
            'cierre_motivo' => 'tiempo_maximo', 'cerrado_en' => '2026-11-28 20:59:00-05', 'proximo_seguimiento_en' => null]);
        $this->foto('2026-11-29 08:00')->assertJson(['estado' => 'tardia']);
        $this->assertSame('CERRADO_AUTOMATICAMENTE', $this->fila($v->id)->estado);
        $this->assertNull(DB::table('transporte.evidencias')->value('viaje_id'));

        // fuera de la ventana de 72 h: sin asignar
        $this->foto('2026-12-02 08:00')->assertJson(['estado' => 'sin_asignar']);
    }

    public function test_ca_l04_sin_viajes_queda_sin_asignar_y_avisa_al_administrador(): void
    {
        DB::table('transporte.conductores')->insert(['nombre' => 'Conductor Prueba', 'licencia' => 'Q99999999', 'persona_id' => $this->conductor]);
        $this->foto('2026-11-28 10:42')->assertJson(['estado' => 'sin_asignar']);
        $this->assertContains('sistema.alerta', $this->tipos($this->admin));
        $this->assertContains('operacion.resultado', $this->tipos($this->conductor));
    }

    public function test_ca_l05_la_misma_foto_reenviada_se_ignora(): void
    {
        $v = $this->salida();
        $png = $this->png();
        $r = $this->foto('2026-11-28 10:42', $png)->assertJson(['estado' => 'asociada']);
        $this->foto('2026-11-28 10:45', $png)->assertJson(['estado' => 'duplicada']);
        $this->assertSame(1, DB::table('transporte.evidencias')->count());

        // reintento de n8n con el mismo mensaje: misma respuesta, nada nuevo
        $inbound = (int) DB::table('transporte.evidencias')->value('inbound_message_id');
        $this->subir($inbound, $png)->assertJson(['estado' => 'asociada', 'evidencia_id' => $r['evidencia_id']]);
        $this->assertSame(1, DB::table('notif.mensajes_salida')->where('tipo_codigo', 'viaje.llegada')->count());
        $this->assertSame(1, count(glob($this->carpetaMedia.'/evidencias/*/*/*')));
        $this->assertSame('LLEGADA_CONFIRMADA', $this->fila($v->id)->estado);
    }

    public function test_ca_l06_fotos_adicionales_se_suman_sin_cambiar_la_hora(): void
    {
        $v = $this->salida();
        $this->foto('2026-11-28 10:42');
        $this->foto('2026-11-28 10:50')->assertJson(['estado' => 'asociada']);
        $this->assertSame(2, DB::table('transporte.evidencias')->where('viaje_id', $v->id)->count());
        $this->assertSame(103, (int) $this->fila($v->id)->tiempo_traslado_min);
        $this->assertSame(1, DB::table('notif.mensajes_salida')->where('tipo_codigo', 'viaje.llegada')->count());

        $this->foto('2026-11-28 11:30')->assertJson(['estado' => 'sin_asignar']);   // fuera de los 15 min
    }

    public function test_ca_l07_foto_de_quien_no_es_conductor_no_registra_llegada(): void
    {
        $v = $this->salida();
        $this->imagen('2026-11-28 10:42', $this->numeroRegistrador)->assertJson(['accion' => 'ninguna', 'motivo' => 'no_conductor']);
        $this->assertSame('ignorado', DB::table('core.inbound_messages')->where('tipo', 'imagen')->value('estado'));
        $this->assertSame('EN_TRANSITO', $this->fila($v->id)->estado);

        // una subida forzada para ese mensaje se rechaza
        $id = (int) DB::table('core.inbound_messages')->where('tipo', 'imagen')->value('id');
        $this->subir($id)->assertStatus(422)->assertJson(['estado' => 'rechazada']);
        $this->assertSame(0, DB::table('transporte.evidencias')->count());
    }

    public function test_archivo_que_no_es_imagen_se_rechaza(): void
    {
        $this->salida();
        $m = $this->imagen('2026-11-28 10:42')->assertJson(['accion' => 'descargar_medio']);
        $this->subir((int) $m['inbound_message_id'], '<?php echo 1;')->assertStatus(422)->assertJson(['motivo' => 'archivo_no_valido']);
        $this->assertSame(0, DB::table('transporte.evidencias')->count());
        $this->assertSame([], glob($this->carpetaMedia.'/evidencias/*/*/*') ?: []);
    }

    public function test_ca_l08_archivo_fuera_de_lo_publico_y_consulta_con_permiso_y_auditada(): void
    {
        $this->salida();
        $id = $this->foto('2026-11-28 10:42')['evidencia_id'];
        $ruta = DB::table('transporte.evidencias')->where('id', $id)->value('archivo_ruta');
        $this->assertMatchesRegularExpression('#^evidencias/2026/11/[0-9a-f-]{36}\.png$#', $ruta);
        $this->assertFileExists($this->carpetaMedia.'/'.$ruta);
        $this->assertStringStartsNotWith(realpath(public_path()), realpath($this->carpetaMedia.'/'.$ruta));

        $this->serverVariables = [];
        $this->get("/evidencias/{$id}")->assertForbidden();   // sin sesión
        $this->actingAs($this->usuario($this->registrador))->get("/evidencias/{$id}")->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->usuario($this->jefe))->get("/evidencias/{$id}")->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->assertSame(1, DB::table('core.audit_log')->where('accion', 'evidencia.ver')->where('entidad_id', $id)->count());

        // ADR-023: purgada por retención → 410 (la evidencia sigue; la foto no), sin registrar una consulta
        DB::table('transporte.evidencias')->where('id', $id)->update(['archivo_purgado_en' => now()]);
        $this->get("/evidencias/{$id}")->assertStatus(410);
        $this->assertSame(1, DB::table('core.audit_log')->where('accion', 'evidencia.ver')->where('entidad_id', $id)->count());
    }

    public function test_ca_l09_regularizacion_desde_el_panel_con_evidencia_tardia(): void
    {
        $v = $this->salida();
        DB::table('transporte.viajes')->where('id', $v->id)->update(['estado' => 'CERRADO_AUTOMATICAMENTE',
            'cierre_motivo' => 'tiempo_maximo', 'cerrado_en' => '2026-11-28 20:59:00-05', 'proximo_seguimiento_en' => null]);
        $evidencia = $this->foto('2026-11-29 08:00')->assertJson(['estado' => 'tardia'])['evidencia_id'];
        $this->suscribir($this->admin, ['viaje.llegada']);

        // M3 (QA ADR-023): una foto ya purgada por retención no se ofrece para regularizar
        $llegadas = app(\App\Dominio\Llegadas\ServicioLlegadas::class);
        DB::table('transporte.evidencias')->where('id', $evidencia)->update(['archivo_purgado_en' => now()]);
        $this->assertSame([], $llegadas->evidenciasParaRegularizar(DB::table('transporte.viajes')->where('id', $v->id)->first()));
        DB::table('transporte.evidencias')->where('id', $evidencia)->update(['archivo_purgado_en' => null]);

        $this->serverVariables = [];
        $this->actingAs($this->usuario($this->jefe));
        Livewire::test(CorregirViaje::class, ['record' => $v->id])
            ->callAction('regularizar', ['evidencia_id' => $evidencia, 'motivo' => 'El conductor envió la foto tarde'])
            ->assertHasNoActionErrors();

        $f = $this->fila($v->id);
        $this->assertSame(['LLEGADA_CONFIRMADA', 'regularizacion', false, true],
            [$f->estado, $f->llegada_fuente, $f->llegada_confiable, $f->regularizado]);
        $this->assertSame('asociada', DB::table('transporte.evidencias')->where('id', $evidencia)->value('estado'));
        $this->assertSame('REGULARIZAR', DB::table('transporte.viaje_historial')->where('viaje_id', $v->id)->orderByDesc('id')->value('accion'));
        $this->assertSame(1, DB::table('core.audit_log')->where('accion', 'viaje.regularizar')->count());
        $aviso = $this->bandeja($this->admin)->firstWhere('tipo_codigo', 'viaje.llegada');
        $this->assertStringContainsString('Regularizada: Sí', $aviso->cuerpo);
        $this->assertSame([], $this->tipos($this->jefe));   // quien regulariza no recibe su propio aviso
    }

    public function test_regularizacion_sin_permiso_o_sin_cierre_automatico_se_rechaza(): void
    {
        $v = $this->salida();
        $this->serverVariables = [];
        $this->actingAs($this->usuario($this->jefe));
        Livewire::test(CorregirViaje::class, ['record' => $v->id])->assertActionHidden('regularizar');

        $this->expectException(\App\Dominio\DatosInvalidos::class);
        app(\App\Dominio\Llegadas\ServicioLlegadas::class)->regularizar($v->id, null,
            CarbonImmutable::parse('2026-11-28 10:00', 'America/Lima'), 'Motivo de prueba', $this->registrador);
    }

    public function test_ca_l10_ninguna_foto_se_envia_a_la_ia(): void
    {
        $this->salida('B67-908', '07:10');
        $this->salida();
        $this->foto('2026-11-28 10:42');
        $this->enviar('1', null, $this->numeroConductor);
        $this->foto('2026-11-28 10:43');
        $this->assertSame(0, DB::table('ia.llamadas')->count());
        $this->assertSame(['ninguno'], DB::table('core.inbound_messages')->where('tipo', 'imagen')->distinct()->pluck('interpretado_por')->all());
    }

    // ------------------------------------------------------------------ revisión qa-seguridad 3.7

    public function test_qa_a1_la_foto_del_segundo_viaje_no_se_suma_al_primero(): void
    {
        $temprano = $this->salida('B67-908', '07:10');
        $tarde = $this->salida();
        $this->foto('2026-11-28 10:42')->assertJson(['estado' => 'pendiente_eleccion']);
        $this->enviar('1', null, $this->numeroConductor)->assertJson(['motivo' => 'llegada_confirmada']);   // el de 08:59
        $this->foto('2026-11-28 10:50')->assertJson(['estado' => 'asociada', 'viaje' => ['codigo' => $temprano->codigo]]);
        $this->assertSame(['LLEGADA_CONFIRMADA', 'LLEGADA_CONFIRMADA'], [$this->fila($temprano->id)->estado, $this->fila($tarde->id)->estado]);
    }

    public function test_qa_b5_envio_posterior_a_la_recepcion_no_deja_la_llegada_en_el_futuro(): void
    {
        $v = $this->salida();
        $this->reloj('2026-11-28 10:42');
        $m = $this->imagen('2026-11-28 10:55');
        $this->subir((int) $m['inbound_message_id'])->assertJson(['estado' => 'asociada']);
        $f = $this->fila($v->id);
        $this->assertSame([103, false], [(int) $f->tiempo_traslado_min, $f->llegada_confiable]);
    }

    public function test_qa_m3_una_descarga_que_nunca_llega_se_cierra_y_se_pide_reenviar(): void
    {
        $this->salida();
        $this->reloj('2026-11-28 10:42');
        $id = (int) $this->imagen('2026-11-28 10:42')['inbound_message_id'];
        DB::table('core.inbound_messages')->where('id', $id)->update(['recibido_en' => DB::raw("now() - interval '31 minutes'")]);
        $this->tarea()->assertJson(['estado' => 'ok', 'resumen' => ['descargas_fallidas' => 1]]);
        $this->assertSame('error', DB::table('core.inbound_messages')->where('id', $id)->value('estado'));
        $this->assertStringContainsString('envíala de nuevo', $this->bandeja($this->conductor)->first()->cuerpo);
        $this->assertContains('sistema.alerta', $this->tipos($this->admin));
        $this->tarea()->assertJson(['resumen' => ['descargas_fallidas' => 0]]);
    }

    public function test_qa_m5_solo_se_ofrecen_fotos_de_la_ventana_y_anteriores_al_siguiente_viaje(): void
    {
        $v = $this->salida();
        DB::table('transporte.viajes')->where('id', $v->id)->update(['estado' => 'CERRADO_AUTOMATICAMENTE',
            'cierre_motivo' => 'tiempo_maximo', 'cerrado_en' => '2026-11-28 20:59:00-05', 'proximo_seguimiento_en' => null]);
        $tardia = $this->foto('2026-11-29 08:00')['evidencia_id'];
        $fuera = $this->foto('2026-12-05 08:00')->assertJson(['estado' => 'sin_asignar'])['evidencia_id'];
        $llegadas = app(\App\Dominio\Llegadas\ServicioLlegadas::class);
        $ofrecidas = array_map(fn ($e) => $e->id, $llegadas->evidenciasParaRegularizar($this->fila($v->id)));
        $this->assertSame([$tardia], $ofrecidas);
        $this->assertNotContains($fuera, $ofrecidas);
        // un viaje abierto no ofrece fotos (ni abre la vista con ?viaje=)
        $abierto = (object) array_merge((array) $this->fila($v->id), ['estado' => 'LLEGADA_PENDIENTE']);
        $this->assertSame([], $llegadas->evidenciasParaRegularizar($abierto));
    }

    public function test_qa_m6_sesion_invalidada_vuelve_al_login_del_panel(): void
    {
        $this->salida();
        $id = $this->foto('2026-11-28 10:42')['evidencia_id'];
        $this->serverVariables = [];
        $this->actingAs($this->usuario($this->jefe))->withSession(['password_hash_web' => 'otro'])
            ->get("/evidencias/{$id}")->assertRedirect(route('filament.panel.auth.login'));
        $this->assertSame(0, DB::table('core.audit_log')->where('accion', 'evidencia.ver')->count());
    }

    public function test_qa_m7_bandeja_de_fotos_sin_asignar_con_permiso_global(): void
    {
        DB::table('transporte.conductores')->insert(['nombre' => 'Conductor Prueba', 'licencia' => 'Q99999999', 'persona_id' => $this->conductor]);
        $id = $this->foto('2026-11-28 10:42')->assertJson(['estado' => 'sin_asignar'])['evidencia_id'];
        $this->serverVariables = [];

        $this->actingAs($this->usuario($this->jefe));
        $this->assertFalse(\App\Filament\Resources\Evidencias\EvidenciaResource::canViewAny());   // permiso solo por fundo
        $this->get("/evidencias/{$id}")->assertForbidden();

        $this->flushSession();
        $this->actingAs($this->usuario($this->admin));
        $this->get("/evidencias/{$id}")->assertOk();
        Livewire::test(\App\Filament\Resources\Evidencias\Pages\ListarEvidencias::class)
            ->assertCanSeeTableRecords([\App\Models\Evidencia::find($id)])
            ->callTableAction('descartar', $id, ['motivo' => 'No es una foto de llegada'])
            ->assertNotified('Foto descartada');
        $this->assertSame('descartada', DB::table('transporte.evidencias')->where('id', $id)->value('estado'));
        $this->assertSame(1, DB::table('core.audit_log')->where('accion', 'evidencia.descartar')->count());
    }
}
