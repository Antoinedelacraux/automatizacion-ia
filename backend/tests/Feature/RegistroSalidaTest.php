<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\EscenarioSalida;
use Tests\TestCase;

/** Registro de salida de punta a punta con datos ficticios, IA simulada y envíos simulados (CA-S01–S11). */
class RegistroSalidaTest extends TestCase
{
    use DatabaseTransactions, EscenarioSalida;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    private function guardarParametro(string $clave, mixed $valor): void
    {
        app(\App\Dominio\Parametros\ServicioParametros::class)->guardar($clave, $valor);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_s01_el_mensaje_de_ejemplo_se_registra_sin_ia(): void
    {
        $jefe = $this->suscriptor('JEFE_FUNDO', $this->fundo);
        $llamadasAntes = DB::table('ia.llamadas')->count();

        $this->enviar(self::MENSAJE_EJEMPLO)->assertOk()
            ->assertJson(['accion' => 'ninguna', 'motivo' => 'registrado', 'pedido_ia' => null]);

        $v = $this->viajePorPlaca('F9J813');
        $this->assertNotNull($v);
        $this->assertSame('PRC-261128-001', $v->codigo);
        $this->assertSame('EN_TRANSITO', $v->estado);
        $this->assertSame('parser', $v->interpretado_por);
        $this->assertSame([500, 10, 0, 10], [(int) $v->total_jabas, (int) $v->total_parihuelas, (int) $v->ganchos, (int) $v->cobertores]);
        $this->assertTrue(CarbonImmutable::parse($v->fecha_salida)->equalTo(CarbonImmutable::parse('2026-11-28T08:59:00-05:00')));
        $lotes = DB::table('transporte.viaje_lotes')->where('viaje_id', $v->id)->orderBy('orden')->get();
        $this->assertSame(['H5', 'H8'], $lotes->pluck('lote_codigo')->all());
        $this->assertSame($lotes[0]->variedad_id, $lotes[1]->variedad_id, 'H8 hereda la variedad de H5 (RN-1.2)');
        $this->assertSame($llamadasAntes, DB::table('ia.llamadas')->count(), 'sin IA');
        $this->assertTrue(DB::table('transporte.viaje_historial')->where('viaje_id', $v->id)->where('accion', 'CREAR')->exists());

        $confirmacion = $this->bandeja($this->registrador)->firstWhere('tipo_codigo', 'registro.confirmacion');
        $this->assertStringContainsString('PRC-261128-001', $confirmacion->cuerpo);
        $this->assertSame(PlantillasTest::ESPERADO, $this->bandeja($jefe)->firstWhere('tipo_codigo', 'viaje.salida')->cuerpo);
        // seguimiento: salida + 180 min (sin ruta) + 30 min de tolerancia
        $this->assertTrue(CarbonImmutable::parse($v->proximo_seguimiento_en)->equalTo(CarbonImmutable::parse('2026-11-28T12:29:00-05:00')));
    }

    public function test_s02_acepta_1_2_10_y_25_lotes(): void
    {
        foreach ([1 => 'AAA101', 2 => 'AAA102', 10 => 'AAA110', 25 => 'AAA125'] as $n => $placa) {
            $this->enviar($this->mensajeConLotes($n, $placa))->assertJson(['motivo' => 'registrado']);
            $v = $this->viajePorPlaca($placa);
            $this->assertSame($n, DB::table('transporte.viaje_lotes')->where('viaje_id', $v->id)->count());
            $this->assertSame(10 * $n, (int) $v->total_jabas);
        }
    }

    public function test_s03_remitente_no_registrado_no_recibe_respuesta_ni_crea_viaje(): void
    {
        $colaAntes = DB::table('notif.mensajes_salida')->count();

        $r = $this->enviar(self::MENSAJE_EJEMPLO, numero: '51900099999')->assertJson(['accion' => 'ninguna', 'motivo' => 'no_autorizado']);

        $this->assertSame('no_autorizado', DB::table('core.inbound_messages')->where('id', $r['inbound_message_id'])->value('estado'));
        $this->assertNull($this->viajePorPlaca('F9J813'));
        $this->assertSame($colaAntes, DB::table('notif.mensajes_salida')->count());
    }

    public function test_s04_el_mismo_id_tres_veces_produce_un_viaje_y_una_tanda_de_notificaciones(): void
    {
        $this->suscriptor('JEFE_FUNDO', $this->fundo);
        $this->enviar(self::MENSAJE_EJEMPLO, 'MISMO-ID-1')->assertJson(['motivo' => 'registrado']);
        $cola = DB::table('notif.mensajes_salida')->count();

        $this->enviar(self::MENSAJE_EJEMPLO, 'MISMO-ID-1')->assertJson(['accion' => 'ninguna', 'motivo' => 'duplicado']);
        $this->enviar(self::MENSAJE_EJEMPLO, 'MISMO-ID-1')->assertJson(['accion' => 'ninguna', 'motivo' => 'duplicado']);

        $this->assertSame(1, DB::table('transporte.viajes')->where('placa_informada', 'F9J813')->count());
        $this->assertSame($cola, DB::table('notif.mensajes_salida')->count());
    }

    public function test_s05_mismo_contenido_con_otro_id_responde_ya_registrado_con_el_codigo(): void
    {
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'registrado']);

        // dentro de la ventana de 10 min (RN-0.1)
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'duplicado']);
        $this->assertStringContainsString('PRC-261128-001', $this->bandeja($this->registrador)->first()->cuerpo);

        // fuera de la ventana: el contenido del viaje es el mismo (RN-2.3)
        DB::table('core.inbound_messages')->update(['recibido_en' => DB::raw("recibido_en - interval '1 hour'")]);
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'duplicado']);
        $respuesta = $this->bandeja($this->registrador)->first();
        $this->assertStringContainsString('ya está registrada', $respuesta->cuerpo);
        $this->assertStringContainsString('PRC-261128-001', $respuesta->cuerpo);
        $this->assertSame(1, DB::table('transporte.viajes')->where('placa_informada', 'F9J813')->count());
    }

    public function test_s06_si_falta_un_dato_se_pregunta_y_se_registra_al_responder(): void
    {
        $sinLicencia = str_replace("LICENCIA: F43099008\n", '', self::MENSAJE_EJEMPLO);

        $this->enviar($sinLicencia)->assertJson(['motivo' => 'pregunta']);
        $this->assertNull($this->viajePorPlaca('F9J813'));
        $pregunta = $this->bandeja($this->registrador)->first();
        $this->assertSame('conversacion.pregunta', $pregunta->tipo_codigo);
        $this->assertStringContainsString('licencia', mb_strtolower($pregunta->cuerpo));

        // una respuesta sin datos reconocibles vuelve a preguntar; el valor solo (único faltante) se acepta
        $this->enviar('F43099008')->assertJson(['motivo' => 'registrado']);
        $v = $this->viajePorPlaca('F9J813');
        $this->assertSame('F43099008', $v->licencia_informada);
        $this->assertSame('resuelta', DB::table('core.conversaciones')->where('persona_id', $this->registrador)->value('estado'));
    }

    public function test_s06_varios_faltantes_se_responden_con_etiquetas(): void
    {
        $incompleto = str_replace(["LICENCIA: F43099008\n", "HORA: 08:59\n"], '', self::MENSAJE_EJEMPLO);
        $this->enviar($incompleto)->assertJson(['motivo' => 'pregunta']);

        $this->enviar("licencia f43099008\nhora 8:59")->assertJson(['motivo' => 'registrado']);
        $this->assertNotNull($this->viajePorPlaca('F9J813'));
    }

    public function test_s07_errores_leves_se_resuelven_sin_ia(): void
    {
        $con_errores = "fudo procom\ndestino safco\nconductor Jaime Lionel Ruiz Qqueso\nlicencia f43099008\nmarca jac\n"
            ."PLACA F9J 813\nfecha 28/11/26\nhora 8.59\nlote h5\nvariedad autumn crisp\njabas 400\nparihuelas 8\n"
            ."lote h8\njabas 100\nparihuelas 2\nganchos 0\ncobertores 10";
        $llamadas = DB::table('ia.llamadas')->count();

        $this->enviar($con_errores)->assertJson(['motivo' => 'registrado']);

        $v = $this->viajePorPlaca('F9J813');
        $this->assertSame('F43099008', $v->licencia_informada);
        $this->assertSame('08:59', CarbonImmutable::parse($v->fecha_salida)->setTimezone('America/Lima')->format('H:i'));
        $this->assertSame($llamadas, DB::table('ia.llamadas')->count());
    }

    public function test_s08_mensaje_libre_con_ia_simulada_sin_valores_inventados(): void
    {
        $libre = 'Salió la F9J-813 de PROCOM a SAFCO el 28/11/2026 a las 8:59, chofer Jaime Lionel Ruiz Qqueso, '
            .'lote H5 AUTUMN CRISP 400 jabas 8 parihuelas, lote H8 100 jabas 2 parihuelas, 10 cobertores';

        $r = $this->enviar($libre)->assertJson(['accion' => 'interpretar_ia']);
        $pedido = $r['pedido_ia'];
        $this->assertSame('mock', $pedido['modo']);
        $this->assertSame('registro_libre_01', $pedido['fixture']);
        $this->assertStringNotContainsString($this->numeroRegistrador, json_encode($pedido), 'sin teléfonos en el prompt');
        $this->assertStringContainsString('<mensaje>', $pedido['user']);

        // la respuesta simulada inventa la licencia y la marca: se anulan y se pregunta la licencia (RN-9.4)
        $this->resultadoIA($pedido)->assertJson(['aceptado' => true, 'motivo' => 'pregunta']);
        $this->assertNull($this->viajePorPlaca('F9J813'));
        $this->assertSame(['licencia', 'marca'], array_values(array_intersect(['licencia', 'marca'],
            json_decode(DB::table('ia.llamadas')->where('id', $pedido['llamada_id'])->value('salida'), true)['faltantes'])));

        // RN-3.12 (ADR-022): interpretado por la IA → se muestra lo entendido y se espera «SÍ»
        $lic = $this->enviar('LICENCIA Q12345678')->assertJson(['motivo' => 'confirmacion']);
        $this->assertNull($this->viajePorPlaca('F9J813'), 'nada se registra sin confirmar');
        $pregunta = $this->bandeja($this->registrador)->where('referencia', "mensaje:{$lic['inbound_message_id']}:conversacion.pregunta")->first();
        foreach (['Placa F9J-813', 'licencia Q12345678', 'PROCOM → SAFCO, 28/11/2026 08:59', 'Lote H5', 'Total: 500 jabas, 10 parihuelas', 'SÍ o NO'] as $t) {
            $this->assertStringContainsString($t, $pregunta->cuerpo);
        }
        $si = $this->enviar('Sí')->assertJson(['motivo' => 'registrado']);
        $v = $this->viajePorPlaca('F9J813');
        $this->assertSame('procesado', DB::table('core.inbound_messages')->where('id', $lic['inbound_message_id'])->value('estado'),
            'M3: la respuesta intermedia no queda esperando');
        $this->assertStringContainsString("— respuesta —\nLICENCIA Q12345678\n— respuesta —\nSí", DB::table('transporte.viaje_historial')
            ->where('viaje_id', $v->id)->where('accion', 'CREAR')->value('mensaje_texto'), 'B1');
        $this->assertSame(['confirmacion', 'parser'], array_values((array) DB::table('core.inbound_messages')
            ->where('id', $si['inbound_message_id'])->first(['intencion', 'interpretado_por'])), 'B2');
        $this->assertSame('procesado', DB::table('core.inbound_messages')->where('id', $r['inbound_message_id'])->value('estado'),
            'el mensaje original deja de esperar respuesta');
        $this->assertSame('ia', $v->interpretado_por);
        $this->assertSame('Q12345678', $v->licencia_informada);
        $this->assertNull($v->marca_informada, 'la marca inventada no llega a la BD');
        $this->assertSame(500, (int) $v->total_jabas);

        // un pedido acepta un solo resultado (RN-0.3)
        $this->resultadoIA($pedido)->assertJson(['aceptado' => false]);
    }

    private const LIBRE = 'Salió la F9J-813 de PROCOM a SAFCO el 28/11/2026 a las 8:59, chofer Jaime Lionel Ruiz Qqueso, '
        .'lote H5 AUTUMN CRISP 400 jabas 8 parihuelas, lote H8 100 jabas 2 parihuelas, 10 cobertores';

    private function resultadoDe(int $mensajeId): array
    {
        return json_decode((string) DB::table('core.inbound_messages')->where('id', $mensajeId)->value('resultado'), true) ?? [];
    }

    public function test_confirmacion_de_registro_no_descarta_y_se_puede_reenviar(): void
    {
        $this->guardarParametro('operaciones.confirmar', 'siempre');   // también los del parser
        $r = $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'confirmacion']);
        $this->assertNull($this->viajePorPlaca('F9J813'));

        // el reenvío exacto del original mientras se espera el SÍ es duplicado y repite la pregunta
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'duplicado']);

        $this->enviar('CANCELAR')->assertJson(['motivo' => 'descartado']);   // B6: «CANCELAR» a secas es un NO
        $this->assertNull($this->viajePorPlaca('F9J813'));
        $this->assertSame('descartado', $this->resultadoDe($r['inbound_message_id'])['conversacion']);
        $this->assertSame('procesado', DB::table('core.inbound_messages')->where('id', $r['inbound_message_id'])->value('estado'));

        // otro «sí» ya no tiene nada pendiente
        $this->enviar('sí')->assertJson(['motivo' => 'sin_conversacion']);
        // M4: lo descartado se puede volver a enviar enseguida (no es duplicado)
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'confirmacion']);
        $this->enviar('si')->assertJson(['motivo' => 'registrado']);
        $this->assertNotNull($this->viajePorPlaca('F9J813'));
    }

    public function test_texto_libre_durante_la_confirmacion_es_un_mensaje_nuevo(): void
    {
        $this->guardarParametro('operaciones.confirmar', 'siempre');
        $r = $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'confirmacion']);

        // M1: no se pierde: se deja sin efecto la confirmación (con aviso) y el texto sigue el camino normal (IA)
        $libre = $this->enviar(self::LIBRE)->assertJson(['accion' => 'interpretar_ia']);
        $this->assertSame('reemplazado', $this->resultadoDe($r['inbound_message_id'])['conversacion']);
        $aviso = $this->bandeja($this->registrador)->firstWhere('referencia', "mensaje:{$libre['inbound_message_id']}:confirmacion_anulada");
        $this->assertStringContainsString('placa F9J-813', $aviso->cuerpo);
        $this->assertFalse(DB::table('core.conversaciones')->where('persona_id', $this->registrador)->where('estado', 'abierta')->exists());
    }

    public function test_resultado_tardio_de_la_ia_reemplaza_la_confirmacion_con_aviso(): void
    {
        $libre = $this->enviar(self::LIBRE)->assertJson(['accion' => 'interpretar_ia']);
        $this->guardarParametro('operaciones.confirmar', 'siempre');
        $r = $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'confirmacion']);

        // M2: llega el resultado de la IA del primer mensaje: abre su pregunta y avisa que la confirmación se anuló
        $this->resultadoIA($libre['pedido_ia'])->assertJson(['motivo' => 'pregunta']);
        $this->assertSame('reemplazado', $this->resultadoDe($r['inbound_message_id'])['conversacion']);
        $pregunta = $this->bandeja($this->registrador)
            ->firstWhere('referencia', "mensaje:{$libre['inbound_message_id']}:conversacion.pregunta");
        $this->assertStringStartsWith('❓ No registré la salida de la placa F9J-813 que esperaba tu SÍ', $pregunta->cuerpo);
    }

    public function test_un_si_despues_del_vencimiento_no_registra(): void
    {
        $this->guardarParametro('operaciones.confirmar', 'siempre');
        $r = $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'confirmacion']);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(31));
        \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::now());
        DB::table('core.conversaciones')->where('mensaje_id', $r['inbound_message_id'])
            ->update(['expira_en' => DB::raw("now() - interval '1 minute'")]);   // now() de PostgreSQL no se mueve

        $this->enviar('SÍ')->assertJson(['motivo' => 'sin_conversacion']);
        $this->assertNull($this->viajePorPlaca('F9J813'));
        $this->assertSame('expirada', $this->resultadoDe($r['inbound_message_id'])['conversacion'], 'M3: el origen se cierra');
    }

    public function test_confirmacion_de_registro_segun_el_parametro(): void
    {
        // por defecto (ia_multiple_o_destructiva) el parser registra directo: test_s01
        $this->guardarParametro('operaciones.confirmar', 'siempre');
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'confirmacion']);
        $this->enviar('SI')->assertJson(['motivo' => 'registrado']);
        $this->assertSame('parser', $this->viajePorPlaca('F9J813')->interpretado_por);
    }

    public function test_con_solo_destructiva_el_registro_de_la_ia_no_se_confirma(): void
    {
        $this->guardarParametro('operaciones.confirmar', 'solo_destructiva');
        $r = $this->enviar(self::LIBRE)->assertJson(['accion' => 'interpretar_ia']);
        $this->resultadoIA($r['pedido_ia'])->assertJson(['motivo' => 'pregunta']);   // falta la licencia (RN-9.4)
        $this->enviar('LICENCIA Q12345678')->assertJson(['motivo' => 'registrado']);
    }

    public function test_s08_salida_invalida_de_la_ia_se_reintenta_una_vez(): void
    {
        $r = $this->enviar('Salida del camión B67-908 rumbo a SAFCO, ya les paso el detalle')->assertJson(['accion' => 'interpretar_ia']);

        $reintento = $this->resultadoIA($r['pedido_ia'])->assertJson(['accion' => 'interpretar_ia', 'motivo' => 'reintento']);
        $this->assertSame('json_invalido.reintento', $reintento['pedido_ia']['fixture']);
        $this->assertSame('error', DB::table('ia.llamadas')->where('id', $r['pedido_ia']['llamada_id'])->value('estado'));

        $this->resultadoIA($reintento['pedido_ia'])->assertJson(['motivo' => 'pregunta']);
        $this->assertSame(2, DB::table('ia.llamadas')->where('inbound_message_id', $r['inbound_message_id'])->count());
    }

    public function test_s09_notificaciones_solo_a_suscriptores_con_permiso_sobre_el_fundo(): void
    {
        $otroFundo = $this->crearFundoCatalogo('OTRO', 'OTR');
        $jefe = $this->suscriptor('JEFE_FUNDO', $this->fundo);
        $jefeDeOtroFundo = $this->suscriptor('JEFE_FUNDO', $otroFundo);
        $gerente = $this->suscriptor('GERENTE', null);
        DB::table('notif.suscripciones')->insert(['persona_id' => $this->registrador, 'tipo_codigo' => 'viaje.salida']);
        $llamadas = DB::table('ia.llamadas')->count();

        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'registrado']);

        $destinatarios = DB::table('notif.mensajes_salida')->where('tipo_codigo', 'viaje.salida')->pluck('persona_id')
            ->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame(collect([$jefe, $gerente])->sort()->values()->all(), $destinatarios);
        $this->assertNotContains($jefeDeOtroFundo, $destinatarios);
        $this->assertNotContains($this->registrador, $destinatarios, 'el autor no recibe la difusión (RN-8.3)');
        $this->assertSame($llamadas, DB::table('ia.llamadas')->count(), 'sin IA para generar notificaciones');
        $this->assertSame(0, DB::table('notif.mensajes_salida')->where('tipo_codigo', 'viaje.salida')->where('estado', '<>', 'pendiente')->count());
    }

    public function test_s10_nueva_salida_de_una_placa_con_viaje_abierto_cierra_el_anterior_sin_hora(): void
    {
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'registrado']);
        $anterior = $this->viajePorPlaca('F9J813');

        $segunda = str_replace(['HORA: 08:59', 'JABAS: 400'], ['HORA: 09:20', 'JABAS: 300'], self::MENSAJE_EJEMPLO);
        $this->enviar($segunda)->assertJson(['motivo' => 'registrado']);

        $cerrado = DB::table('transporte.viajes')->where('id', $anterior->id)->first();
        $this->assertSame('CERRADO_AUTOMATICAMENTE', $cerrado->estado);
        $this->assertSame('nueva_salida_misma_placa', $cerrado->cierre_motivo);
        $this->assertNull($cerrado->llegada_en);
        $nuevo = $this->viajePorPlaca('F9J813');
        $this->assertSame('PRC-261128-002', $nuevo->codigo);
        $this->assertSame(2, (int) $nuevo->numero_viaje_dia);
    }

    public function test_s11_un_fundo_nuevo_funciona_solo_con_datos_de_catalogo(): void
    {
        $nuevo = $this->crearFundoCatalogo('SANTA_ROSA', 'STR', ['SANTA ROSA']);
        $this->asignarRol($this->registrador, 'REGISTRADOR', $nuevo);

        $this->enviar(str_replace('FUNDO: PROCOM', 'FUNDO: Santa Rosa', self::MENSAJE_EJEMPLO))->assertJson(['motivo' => 'registrado']);

        $this->assertSame('STR-261128-001', $this->viajePorPlaca('F9J813')->codigo);
    }

    public function test_sin_permiso_sobre_el_fundo_se_rechaza(): void
    {
        $otro = $this->crearFundoCatalogo('AJENO', 'AJN');

        $this->enviar(str_replace('FUNDO: PROCOM', 'FUNDO: AJENO', self::MENSAJE_EJEMPLO))->assertJson(['motivo' => 'rechazada']);

        $this->assertNull($this->viajePorPlaca('F9J813'));
        $this->assertStringContainsString('No tienes permiso', $this->bandeja($this->registrador)->first()->cuerpo);
        $this->assertGreaterThan(0, $otro);
    }

    public function test_fundo_desconocido_y_fecha_futura_se_preguntan(): void
    {
        $this->enviar(str_replace(['FUNDO: PROCOM', 'HORA: 08:59'], ['FUNDO: INEXISTENTE', 'HORA: 23:00'], self::MENSAJE_EJEMPLO))
            ->assertJson(['motivo' => 'pregunta']);

        $pregunta = $this->bandeja($this->registrador)->first()->cuerpo;
        $this->assertStringContainsString('No reconozco el fundo «INEXISTENTE»', $pregunta);
        $this->assertStringContainsString('futuro', $pregunta);
    }

    public function test_saludos_y_mensajes_libres_desconocidos(): void
    {
        $this->enviar('Hola')->assertJson(['accion' => 'ninguna', 'motivo' => 'irrelevante']);

        $r = $this->enviar('¿Cuántos camiones salieron ayer?')->assertJson(['accion' => 'interpretar_ia']);
        $this->assertSame('desconocida', $r['pedido_ia']['fixture']);
        $this->resultadoIA($r['pedido_ia'])->assertJson(['motivo' => 'desconocida']);
        $this->assertStringContainsString('No entendí', $this->bandeja($this->registrador)->first()->cuerpo);
    }

    public function test_un_fallo_a_mitad_deja_el_mensaje_listo_para_el_reintento(): void
    {
        DB::table('notif.tipos')->where('codigo', 'registro.confirmacion')->update(['activo' => false]);   // provoca el fallo

        $this->enviar(self::MENSAJE_EJEMPLO, 'REINTENTO-1')->assertStatus(500);
        $id = DB::table('core.inbound_messages')->where('provider_message_id', 'REINTENTO-1')->value('id');
        $this->assertSame('recibido', DB::table('core.inbound_messages')->where('id', $id)->value('estado'));
        $this->assertTrue(DB::table('core.error_log')->where('mensaje_id', $id)->exists());
        $this->assertNull($this->viajePorPlaca('F9J813'));

        DB::table('notif.tipos')->where('codigo', 'registro.confirmacion')->update(['activo' => true]);
        $this->enviar(self::MENSAJE_EJEMPLO, 'REINTENTO-1')->assertJson(['motivo' => 'registrado']);
    }

    public function test_la_misma_respuesta_dos_veces_en_una_conversacion_no_es_duplicado(): void
    {
        $sinCantidades = str_replace(["JABAS: 400\n", "JABAS: 100\n"], '', self::MENSAJE_EJEMPLO);
        $this->enviar($sinCantidades)->assertJson(['motivo' => 'pregunta']);

        $this->enviar('JABAS 250')->assertJson(['motivo' => 'pregunta']);     // completa H5
        $this->enviar('JABAS 250')->assertJson(['motivo' => 'registrado']);   // mismo texto: completa H8
        $this->assertSame(500, (int) $this->viajePorPlaca('F9J813')->total_jabas);
    }

    public function test_una_salida_atrasada_no_cierra_un_viaje_mas_reciente(): void
    {
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'registrado']);
        $atrasada = str_replace(['FECHA: 28/11/2026', 'JABAS: 400'], ['FECHA: 27/11/2026', 'JABAS: 300'], self::MENSAJE_EJEMPLO);

        $this->enviar($atrasada)->assertJson(['motivo' => 'rechazada']);

        $this->assertSame('EN_TRANSITO', $this->viajePorPlaca('F9J813')->estado);
        $this->assertSame(1, DB::table('transporte.viajes')->where('placa_informada', 'F9J813')->count());
    }

    public function test_entrada_valida_el_contrato_y_exige_token(): void
    {
        $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/mensajes', ['canal' => 'whatsapp'],
            ['Authorization' => "Bearer {$this->token}"])->assertStatus(422);
        $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/mensajes', [])->assertStatus(401);
    }
}
