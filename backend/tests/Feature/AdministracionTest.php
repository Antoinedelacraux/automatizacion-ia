<?php

namespace Tests\Feature;

use App\Dominio\Catalogos\ServicioCatalogos;
use App\Dominio\DatosInvalidos;
use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Permisos\EvaluadorPermisos;
use App\Dominio\Permisos\ServicioMatriz;
use App\Dominio\Personas\ServicioPersonas;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\DatosDePrueba;
use Tests\TestCase;

/** Administración de personas, permisos, catálogos y parámetros (fase 3.4, CA-P03–P09 y P11). */
class AdministracionTest extends TestCase
{
    use DatabaseTransactions, DatosDePrueba;

    private ServicioPersonas $personas;
    private int $admin;
    private int $procom;
    private int $agritac;

    protected function setUp(): void
    {
        parent::setUp();
        $this->personas = app(ServicioPersonas::class);
        $this->admin = $this->crearPersona(['nombre' => 'Admin Prueba']);
        $this->asignarRol($this->admin, 'ADMIN');
        $this->procom = $this->crearFundo('PROCOM_T');
        $this->agritac = $this->crearFundo('AGRITAC_T');
    }

    private function puede(int $p, string $permiso, ?int $fundo = null): bool
    {
        return app(EvaluadorPermisos::class)->puede($p, $permiso, $fundo);
    }

    private array $datosPorDefecto = [];

    private function datos(array $extra = []): array
    {
        return array_merge(['nombre' => 'Jefe Prueba', 'activo' => true, 'es_prueba' => true, 'notas' => null,
            'numeros' => [], 'roles' => [], 'permisos' => [], 'suscripciones' => []], $this->datosPorDefecto, $extra);
    }

    /** Jefe de PROCOM que gestiona personas sin panel.roles.admin. */
    private function gestor(): int
    {
        $g = $this->crearPersona();
        $this->asignarRol($g, 'JEFE_FUNDO', $this->procom);
        $this->permisoExplicito($g, 'panel.personas', 'permitir');
        $this->datosPorDefecto = ['es_prueba' => false];

        return $g;
    }

    private function falla(callable $f, string $contiene): void
    {
        try {
            $f();
            $this->fail("Se esperaba DatosInvalidos: {$contiene}");
        } catch (DatosInvalidos $e) {
            $this->assertStringContainsString($contiene, $e->getMessage());
        }
    }

    public function test_p03_alta_con_numero_rol_por_fundo_y_suscripcion_en_una_operacion(): void
    {
        $id = $this->personas->guardar(null, $this->datos([
            'numeros' => [['numero' => '+51 900 000 071', 'es_destino' => true]],
            'roles' => [['rol' => 'JEFE_FUNDO', 'fundo_id' => $this->procom]],
            'suscripciones' => [['tipo_codigo' => 'viaje.salida', 'fundo_id' => $this->procom]],
        ]), $this->admin);

        $p = $this->personas->instantanea($id);
        $this->assertSame('51900000071', $p['numeros'][0]['numero']);
        $this->assertSame([['rol' => 'JEFE_FUNDO', 'fundo_id' => $this->procom, 'vigente_hasta' => null]], $p['roles']);
        $this->assertSame('viaje.salida', $p['suscripciones'][0]['tipo_codigo']);
        $this->assertTrue($this->puede($id, 'viaje.ver', $this->procom));
        $this->assertFalse($this->puede($id, 'viaje.ver', $this->agritac));
        $this->assertTrue(DB::table('core.audit_log')->where('accion', 'persona.crear')->where('entidad_id', (string) $id)
            ->where('actor_id', $this->admin)->where('canal', 'panel')->exists());
    }

    public function test_p04_numero_mal_formado_o_duplicado_se_rechaza(): void
    {
        $this->assertSame('51900000077', ServicioPersonas::normalizarNumero('900 000 077'));
        $this->assertNull(ServicioPersonas::normalizarNumero('12ab'));
        $this->assertNull(ServicioPersonas::normalizarNumero('+0 123'));

        $otro = $this->crearPersona();
        $numero = DB::table('iam.identidades')->where('id', $this->crearIdentidad($otro))->value('identificador');

        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['numeros' => [['numero' => 'abc123']]]), $this->admin), 'no es válido');
        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['numeros' => [['numero' => '+'.$numero]]]), $this->admin), 'otra persona');
        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['numeros' => [['numero' => '51900000072'], ['numero' => '+51 900 000 072']]]), $this->admin), 'repetido');
    }

    public function test_p05_desactivar_detiene_envios_pendientes_y_acceso_al_bot(): void
    {
        $id = $this->personas->guardar(null, $this->datos([
            'numeros' => [['numero' => '51900000073']], 'roles' => [['rol' => 'REGISTRADOR', 'fundo_id' => $this->procom]],
        ]), $this->admin);
        $identidad = (int) DB::table('iam.identidades')->where('persona_id', $id)->value('id');
        $pendiente = $this->encolar($id, $identidad);
        $enviado = $this->encolar($id, $identidad, extra: ['estado' => 'enviado']);

        $this->personas->guardar($id, array_merge($this->personas->instantanea($id), ['activo' => false]), $this->admin);

        $this->assertSame('cancelado', DB::table('notif.mensajes_salida')->where('id', $pendiente)->value('estado'));
        $this->assertSame('enviado', DB::table('notif.mensajes_salida')->where('id', $enviado)->value('estado'));
        $this->assertFalse($this->puede($id, 'viaje.registrar', $this->procom));

        $token = 'token-de-prueba-0123456789abcdef0123456789abcdef';
        config(['plataforma.interno.token' => $token]);
        $this->withServerVariables(['AP_VHOST' => 'interno'])->postJson('/interno/mensajes', [
            'canal' => 'whatsapp', 'instancia' => 'bot-prueba', 'provider_message_id' => 'P05-'.$id,
            'remitente' => ['tipo' => 'phone', 'id' => '51900000073', 'alt_id' => null], 'tipo' => 'texto',
            'texto' => 'Hola', 'media' => null, 'enviado_en' => '2026-11-28T09:30:00-05:00', 'payload_crudo' => [],
        ], ['Authorization' => "Bearer {$token}"])->assertJson(['motivo' => 'no_autorizado']);
    }

    public function test_p06_los_seis_ejemplos_de_suscripciones(): void
    {
        $ejemplos = [
            'Jefe A de PROCOM' => [[['JEFE_FUNDO', $this->procom]], [['viaje.salida', $this->procom]]],
            'Jefe B de AGRITAC' => [[['JEFE_FUNDO', $this->agritac]], [['viaje.salida', $this->agritac], ['viaje.llegada', $this->agritac]]],
            'Gerente' => [[['GERENTE', null]], [['reporte.consolidado', null]]],
            'Administrador' => [[['ADMIN', null]], [['sistema.alerta', null], ['viaje.cierre_automatico', null]]],
            'Jefe C de PROCOM' => [[['JEFE_FUNDO', $this->procom]], [['viaje.salida', $this->procom], ['viaje.llegada', $this->procom], ['viaje.correccion', $this->procom]]],
            'Gerente general' => [[['GERENTE', null]], [['viaje.salida', null], ['viaje.llegada', null], ['reporte.consolidado', null]]],
        ];
        foreach ($ejemplos as $nombre => [$roles, $subs]) {
            $id = $this->personas->guardar(null, $this->datos([
                'nombre' => $nombre,
                'roles' => array_map(fn ($r) => ['rol' => $r[0], 'fundo_id' => $r[1]], $roles),
                'suscripciones' => array_map(fn ($s) => ['tipo_codigo' => $s[0], 'fundo_id' => $s[1]], $subs),
            ]), $this->admin);
            $this->assertCount(count($subs), $this->personas->instantanea($id)['suscripciones'], $nombre);
        }

        // solo fundos y tipos con permiso notif.*
        $this->falla(fn () => $this->personas->guardar(null, $this->datos([
            'roles' => [['rol' => 'JEFE_FUNDO', 'fundo_id' => $this->procom]],
            'suscripciones' => [['tipo_codigo' => 'viaje.salida', 'fundo_id' => $this->agritac]],
        ]), $this->admin), 'no tiene el permiso');
        $this->falla(fn () => $this->personas->guardar(null, $this->datos([
            'suscripciones' => [['tipo_codigo' => 'registro.confirmacion', 'fundo_id' => null]],
        ]), $this->admin), 'no admite suscripción');
    }

    public function test_p07_la_matriz_se_refleja_de_inmediato_y_exige_roles_admin(): void
    {
        $registrador = $this->crearPersona();
        $this->asignarRol($registrador, 'REGISTRADOR', $this->procom);
        $matriz = app(ServicioMatriz::class);
        $this->assertTrue($this->puede($registrador, 'viaje.registrar', $this->procom));

        $matriz->cambiar('REGISTRADOR', 'viaje.registrar', false, $this->admin);
        $this->assertFalse($this->puede($registrador, 'viaje.registrar', $this->procom));
        $matriz->cambiar('REGISTRADOR', 'viaje.registrar', true, $this->admin);
        $this->assertTrue($this->puede($registrador, 'viaje.registrar', $this->procom));
        $this->assertSame(2, DB::table('core.audit_log')->where('entidad_id', 'REGISTRADOR:viaje.registrar')->count());

        $this->falla(fn () => $matriz->cambiar('ADMIN', 'panel.acceso', false, $this->admin), 'ADMIN');
        $gestor = $this->crearPersona();
        $this->permisoExplicito($gestor, 'panel.permisos', 'permitir');
        $this->falla(fn () => $matriz->cambiar('GERENTE', 'panel.ia', false, $gestor), 'panel.roles.admin');

        $efectivos = collect($matriz->efectivos($registrador))->keyBy('permiso');
        $this->assertStringContainsString('PROCOM_T', $efectivos['viaje.registrar']['alcance']);
    }

    public function test_p08_parametro_por_ruta_tiene_precedencia_sobre_el_del_fundo(): void
    {
        $destino = (int) DB::table('transporte.destinos')->insertGetId(['codigo' => 'DEST_T', 'nombre' => 'Destino']);
        $ruta = app(ServicioCatalogos::class)->guardar('ruta', null,
            ['fundo_id' => $this->procom, 'destino_id' => $destino, 'tiempo_estimado_min' => 90], $this->admin);
        $parametros = app(ServicioParametros::class);

        $parametros->guardar('seguimiento.tolerancia_min', 40, ['fundo' => $this->procom], $this->admin);
        $parametros->guardar('seguimiento.tolerancia_min', 15, ['ruta' => $ruta], $this->admin);

        $this->assertSame(15, $parametros->valor('seguimiento.tolerancia_min', $this->procom, $destino, $ruta));
        $this->assertSame(40, $parametros->valor('seguimiento.tolerancia_min', $this->procom, $destino));
    }

    public function test_p09_actividad_de_una_persona(): void
    {
        $id = $this->personas->guardar(null, $this->datos(['numeros' => [['numero' => '51900000074']]]), $this->admin);
        $identidad = (int) DB::table('iam.identidades')->where('persona_id', $id)->value('id');
        $this->encolar($id, $identidad);
        DB::table('core.inbound_messages')->insert(['canal' => 'whatsapp', 'instancia' => 'bot', 'provider_message_id' => 'P09-'.$id,
            'remitente_tipo' => 'phone', 'remitente_id' => '51900000074', 'tipo' => 'texto', 'texto' => 'Hola',
            'enviado_en' => now(), 'persona_id' => $id, 'estado' => 'procesado', 'payload_crudo' => '{}']);

        $a = $this->personas->actividad($id);
        $this->assertSame('Hola', $a['recibidos'][0]['texto']);
        $this->assertSame('viaje.salida', $a['enviados'][0]['tipo']);
        $this->assertSame('persona.crear', $a['cambios'][0]['accion']);
        $this->assertSame([], $a['viajes']);
    }

    public function test_p11_salvaguardas_de_asignacion(): void
    {
        // RN-10.1: nadie modifica sus propios roles
        $this->falla(fn () => $this->personas->guardar($this->admin, array_merge($this->personas->instantanea($this->admin),
            ['roles' => [['rol' => 'ADMIN', 'fundo_id' => null], ['rol' => 'GERENTE', 'fundo_id' => null]]]), $this->admin), 'propios');
        $this->falla(fn () => $this->personas->guardar($this->admin, array_merge($this->personas->instantanea($this->admin),
            ['suscripciones' => [['tipo_codigo' => 'sistema.alerta', 'fundo_id' => null]]]), $this->admin), 'propios');
        // pero sí sus datos y otras suscripciones
        $this->personas->guardar($this->admin, array_merge($this->personas->instantanea($this->admin),
            ['nombre' => 'Admin Renombrado', 'suscripciones' => [['tipo_codigo' => 'viaje.salida', 'fundo_id' => null]]]), $this->admin);

        // gestor sin panel.roles.admin: jefe de PROCOM con permiso para gestionar personas
        $gestor = $this->crearPersona();
        $this->asignarRol($gestor, 'JEFE_FUNDO', $this->procom);
        $this->permisoExplicito($gestor, 'panel.personas', 'permitir');
        $this->datosPorDefecto = ['es_prueba' => false];   // marcar personas de prueba requiere panel.roles.admin

        $ok = $this->personas->guardar(null, $this->datos(['roles' => [['rol' => 'REGISTRADOR', 'fundo_id' => $this->procom]]]), $gestor);
        $this->assertTrue($this->puede($ok, 'viaje.registrar', $this->procom));
        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['roles' => [['rol' => 'REGISTRADOR', 'fundo_id' => $this->agritac]]]), $gestor), 'en ese fundo');
        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['roles' => [['rol' => 'ADMIN', 'fundo_id' => null]]]), $gestor), 'panel.roles.admin');
        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['roles' => [['rol' => 'GERENTE', 'fundo_id' => null]]]), $gestor), 'no tienes el permiso');
        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['permisos' => [
            ['permiso' => 'panel.parametros', 'fundo_id' => null, 'efecto' => 'permitir', 'motivo' => 'Prueba de concesión']]]), $gestor), 'no lo tienes');
        $this->falla(fn () => $this->personas->guardar($this->admin, array_merge($this->personas->instantanea($this->admin),
            ['activo' => false]), $gestor), 'panel.roles.admin');
    }

    public function test_p11_quien_tiene_mas_permisos_solo_lo_cambia_un_superadministrador(): void
    {
        $gestor = $this->gestor();
        $ficha = fn (array $cambio) => array_merge($this->personas->instantanea($this->admin), $cambio);

        // no le pone su número a un administrador, no le quita alertas ni lo deja sin acceso con «denegar»
        $this->falla(fn () => $this->personas->guardar($this->admin, $ficha(['numeros' => [['numero' => '51900000078', 'es_destino' => true]]]), $gestor), 'panel.roles.admin');
        $this->falla(fn () => $this->personas->guardar($this->admin, $ficha(['permisos' => [
            ['permiso' => 'panel.acceso', 'fundo_id' => null, 'efecto' => 'denegar', 'motivo' => 'Bloqueo de prueba']]]), $gestor), 'panel.roles.admin');
        $this->assertTrue($this->puede($this->admin, 'panel.acceso'));
        // sí puede corregir su nombre
        $this->personas->guardar($this->admin, $ficha(['nombre' => 'Admin Corregido']), $gestor);

        // tampoco a quien tiene un permiso especial que el gestor no tiene
        $especial = $this->crearPersona();
        $this->permisoExplicito($especial, 'panel.parametros', 'permitir');
        DB::table('iam.persona_permisos')->where('persona_id', $especial)->update(['motivo' => 'Permiso especial de prueba']);
        $this->falla(fn () => $this->personas->guardar($especial, array_merge($this->personas->instantanea($especial), ['activo' => false]), $gestor), 'panel.roles.admin');

        // a un igual sí lo gestiona (desactivar, números)
        $igual = $this->personas->guardar(null, $this->datos(['roles' => [['rol' => 'REGISTRADOR', 'fundo_id' => $this->procom]]]), $gestor);
        $this->personas->guardar($igual, array_merge($this->personas->instantanea($igual),
            ['numeros' => [['numero' => '51900000079', 'es_destino' => true]], 'activo' => false]), $gestor);
        $this->assertFalse((bool) DB::table('iam.personas')->where('id', $igual)->value('activo'));
    }

    public function test_p11_marcar_persona_de_prueba_requiere_superadministrador(): void
    {
        $gestor = $this->gestor();
        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['es_prueba' => true]), $gestor), 'prueba');
        $id = $this->personas->guardar(null, $this->datos(), $gestor);
        $this->falla(fn () => $this->personas->guardar($id, array_merge($this->personas->instantanea($id), ['es_prueba' => true]), $gestor), 'prueba');
        $this->personas->guardar($id, array_merge($this->personas->instantanea($id), ['es_prueba' => true]), $this->admin);
        $this->assertTrue((bool) DB::table('iam.personas')->where('id', $id)->value('es_prueba'));
    }

    public function test_rol_vencido_no_impide_editar_y_fecha_invalida_se_rechaza(): void
    {
        $id = $this->personas->guardar(null, $this->datos(['roles' => [['rol' => 'REGISTRADOR', 'fundo_id' => $this->procom]]]), $this->admin);
        DB::table('iam.persona_roles')->where('persona_id', $id)->update(['vigente_desde' => '2020-01-01', 'vigente_hasta' => '2020-12-31']);
        $this->personas->guardar($id, array_merge($this->personas->instantanea($id), ['notas' => 'Solo cambian las notas']), $this->admin);
        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['roles' => [['rol' => 'REGISTRADOR', 'fundo_id' => null, 'vigente_hasta' => '2020-01-01']]]), $this->admin), 'ya terminó');
        $this->falla(fn () => $this->personas->guardar(null, $this->datos(['roles' => [['rol' => 'REGISTRADOR', 'fundo_id' => null, 'vigente_hasta' => 'mañana']]]), $this->admin), 'no es válida');
    }

    public function test_catalogos_normalizan_y_validan(): void
    {
        $c = app(ServicioCatalogos::class);
        $id = $c->guardar('fundo', null, ['codigo' => 'santa rosa', 'nombre' => 'Fundo Santa Rosa',
            'alias' => 'Sta Rosa, santa rósa', 'prefijo_viaje' => 'str'], $this->admin);
        $f = DB::table('transporte.fundos')->where('id', $id)->first();
        $this->assertSame(['SANTA_ROSA', 'STR'], [$f->codigo, $f->prefijo_viaje]);
        $this->assertSame(['STA ROSA', 'SANTA ROSA'], ServicioCatalogos::leerArregloPg($f->alias));

        $this->falla(fn () => $c->guardar('fundo', null, ['codigo' => 'OTRO', 'nombre' => 'Otro', 'alias' => 'sta rosa',
            'prefijo_viaje' => 'OTR'], $this->admin), 'otro registro');
        $this->falla(fn () => $c->guardar('fundo', null, ['codigo' => 'OTRO', 'nombre' => 'Otro', 'prefijo_viaje' => 'STR'], $this->admin), 'prefijo');

        $v = $c->guardar('vehiculo', null, ['placa' => 'f9j 813', 'marca' => 'jac'], $this->admin);
        $this->assertSame('F9J-813', DB::table('transporte.vehiculos')->where('id', $v)->value('placa_display'));
        $this->falla(fn () => $c->guardar('vehiculo', null, ['placa' => 'F9J-813'], $this->admin), 'placa');

        $c->guardar('conductor', null, ['nombre' => 'juan  PÉREZ', 'licencia' => 'q-1234567'], $this->admin);
        $this->falla(fn () => $c->guardar('conductor', null, ['nombre' => 'Otro Conductor', 'licencia' => 'Q1234567'], $this->admin), 'licencia');

        $sinPermiso = $this->crearPersona();
        $this->falla(fn () => $c->guardar('destino', null, ['codigo' => 'X1', 'nombre' => 'X'], $sinPermiso), 'permiso');
        $this->assertTrue(DB::table('core.audit_log')->where('accion', 'fundo.crear')->where('entidad_id', (string) $id)->exists());
    }
}
