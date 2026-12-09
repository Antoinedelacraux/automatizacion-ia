<?php

namespace Tests\Feature;

use App\Dominio\Cola\ServicioCola;
use App\Dominio\Plantillas\PlantillaInvalida;
use App\Dominio\Plantillas\ServicioPlantillas;
use App\Filament\Resources\Plantillas\Pages\EditarPlantilla;
use App\Filament\Resources\Plantillas\Pages\ListarPlantillas;
use App\Filament\Resources\Plantillas\RelationManagers\VersionesRelationManager;
use App\Models\Plantilla;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\EscenarioSalida;
use Tests\TestCase;

/** Editor de plantillas del panel (fase 3.5, CA-T01–T08) con datos ficticios y envíos simulados. */
class PlantillasPanelTest extends TestCase
{
    use DatabaseTransactions, EscenarioSalida;

    private int $admin;

    private int $plantilla;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->admin = $this->crearPersona(['nombre' => 'Admin Plantillas']);
        $this->asignarRol($this->admin, 'ADMIN');
        $this->actingAs($this->usuario($this->admin));
        $this->plantilla = (int) DB::table('notif.plantillas')->where('tipo_codigo', 'viaje.salida')->whereNull('rol_codigo')->value('id');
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

    private function versiones(): \Illuminate\Support\Collection
    {
        return DB::table('notif.plantilla_versiones')->where('plantilla_id', $this->plantilla)->orderBy('version')->get();
    }

    public function test_t01_t07_editar_con_vista_previa_y_validacion_antes_de_guardar(): void
    {
        $antes = $this->versiones()->count();

        Livewire::test(EditarPlantilla::class, ['record' => $this->plantilla])
            ->assertSee('SALIDA DE CAMIÓN')                 // vista previa con datos de ejemplo
            ->assertSee('Plantilla válida')
            ->fillForm(['cuerpo' => "🚛 {{placa}}\n{{variable_mala}}"])
            ->assertSee('variable_mala')                     // CA-T07: señalada en la vista previa, antes de guardar
            ->call('save')
            ->assertHasFormErrors(['cuerpo']);
        $this->assertSame($antes, $this->versiones()->count());

        // CA-T01: otro orden, otro título y menos campos, sin tocar código
        Livewire::test(EditarPlantilla::class, ['record' => $this->plantilla])
            ->fillForm(['cuerpo' => "✅ DESPACHO\n📍 {{destino}} · 🚘 {{placa}}\n{{detalle_lotes}}", 'nota' => 'Formato corto'])
            ->assertSee('DESPACHO')
            ->call('save')
            ->assertHasNoFormErrors();
        $ultima = $this->versiones()->last();
        $this->assertSame(['borrador', 'Formato corto', $this->admin], [$ultima->estado, $ultima->nota, (int) $ultima->creado_por]);
        $this->assertStringStartsWith('✅ DESPACHO', $ultima->cuerpo);

        // la página completa: el área de texto que reciben los botones de variables y emojis, y la lista de versiones
        $this->get("/plantillas/{$this->plantilla}/editar")->assertOk()
            ->assertSee('id="plantilla-cuerpo"', false)->assertSee('{{codigo_viaje}}', false)->assertSee('Versiones')
            ->assertSee('width=device-width', false);

        // guardar sin cambios no crea otra versión
        Livewire::test(EditarPlantilla::class, ['record' => $this->plantilla])->call('save');
        $this->assertSame($antes + 1, $this->versiones()->count());
    }

    public function test_t02_vista_previa_con_un_viaje_real_que_el_usuario_puede_ver(): void
    {
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'registrado']);
        $viaje = $this->viajePorPlaca('F9J813');

        Livewire::test(EditarPlantilla::class, ['record' => $this->plantilla])
            ->fillForm(['muestra' => 'viaje', 'viaje_id' => $viaje->id])
            ->assertSee('Viaje PRC-261128-001')
            ->assertSee('PRC-261128-001');

        $servicio = app(ServicioPlantillas::class);
        $r = $servicio->vistaPrevia('viaje.salida', '{{codigo_viaje}} {{fundo}} {{total_jabas}}', null, $viaje->id, $this->admin);
        $this->assertSame([], $r['errores']);
        $this->assertSame('PRC-261128-001 PROCOM 500', $r['texto']);

        // un jefe de otro fundo no puede usar ese viaje (CA-P02), ni manipulando el estado del formulario
        $otro = $this->crearFundoCatalogo('OTRO', 'OTR');
        $jefe = $this->crearPersona();
        $this->asignarRol($jefe, 'JEFE_FUNDO', $otro);
        $this->permisoExplicito($jefe, 'panel.plantillas.editar', 'permitir');
        $r = $servicio->vistaPrevia('viaje.salida', '{{codigo_viaje}}', null, $viaje->id, $jefe);
        $this->assertNull($r['texto']);
        $this->assertStringContainsString('No puedes usar ese viaje', $r['errores'][0]);

        $this->flushSession();
        $this->actingAs($this->usuario($jefe));
        Livewire::test(EditarPlantilla::class, ['record' => $this->plantilla])
            ->set('data.muestra', 'viaje')->set('data.viaje_id', $viaje->id)
            ->assertSee('No puedes usar ese viaje')
            ->assertDontSee('PRC-261128-001')
            ->assertDontSee('F9J-813');
    }

    public function test_t03_publicar_crea_version_y_los_mensajes_nuevos_la_usan(): void
    {
        $jefe = $this->suscriptor('JEFE_FUNDO', $this->fundo);

        Livewire::test(EditarPlantilla::class, ['record' => $this->plantilla])
            ->fillForm(['cuerpo' => "🚛 SALIDA {{codigo_viaje}}\n🚘 {{placa}} → {{destino}}"])
            ->callAction('publicar')
            ->assertHasNoActionErrors();

        $publicada = (int) DB::table('notif.plantillas')->where('id', $this->plantilla)->value('version_publicada_id');
        $this->assertSame('publicada', DB::table('notif.plantilla_versiones')->where('id', $publicada)->value('estado'));
        $this->assertSame(1, $this->versiones()->where('estado', 'publicada')->count());

        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'registrado']);
        $m = $this->bandeja($jefe)->firstWhere('tipo_codigo', 'viaje.salida');
        $this->assertSame("🚛 SALIDA PRC-261128-001\n🚘 F9J-813 → SAFCO", $m->cuerpo);
        $this->assertSame($publicada, (int) $m->plantilla_version_id);
    }

    public function test_t04_restaurar_crea_una_version_nueva_con_ese_contenido(): void
    {
        $original = $this->versiones()->firstWhere('estado', 'publicada');
        $servicio = app(ServicioPlantillas::class);
        $servicio->publicar($servicio->guardarBorrador($this->plantilla, '{{placa}}'));

        Livewire::test(VersionesRelationManager::class, ['ownerRecord' => Plantilla::find($this->plantilla), 'pageClass' => EditarPlantilla::class])
            ->assertSee('Versiones')
            ->callTableAction('restaurar', $original->id);

        $nueva = $this->versiones()->last();
        $this->assertSame('borrador', $nueva->estado);
        $this->assertSame($original->cuerpo, $nueva->cuerpo);
        $this->assertSame($original->fragmento_lote, $nueva->fragmento_lote);
        $this->assertGreaterThan((int) $original->version, (int) $nueva->version);
        $this->assertSame("Restaurada desde la versión {$original->version}", $nueva->nota);
    }

    public function test_t05_plantilla_por_rol_gerente_la_recibe_y_jefe_la_general(): void
    {
        $llamadas = DB::table('ia.llamadas')->count();
        Livewire::test(ListarPlantillas::class)
            ->callAction('porRol', ['tipo' => 'viaje.salida', 'rol' => 'GERENTE'])
            ->assertHasNoActionErrors();
        $deGerente = (int) DB::table('notif.plantillas')->where('tipo_codigo', 'viaje.salida')->where('rol_codigo', 'GERENTE')->value('id');
        $this->assertGreaterThan(0, $deGerente);

        $servicio = app(ServicioPlantillas::class);
        $servicio->publicar($servicio->guardarBorrador($deGerente, '📊 GERENCIA {{codigo_viaje}}: {{total_jabas}} jabas', null, null, $this->admin), $this->admin);

        $gerente = $this->suscriptor('GERENTE', null);
        $jefe = $this->suscriptor('JEFE_FUNDO', $this->fundo);
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'registrado']);

        $this->assertSame('📊 GERENCIA PRC-261128-001: 500 jabas', $this->bandeja($gerente)->firstWhere('tipo_codigo', 'viaje.salida')->cuerpo);
        $this->assertSame(PlantillasTest::ESPERADO, $this->bandeja($jefe)->firstWhere('tipo_codigo', 'viaje.salida')->cuerpo);
        $this->assertSame($llamadas, DB::table('ia.llamadas')->count(), 'CA-T08: sin IA');

        // no se duplica
        $this->expectException(PlantillaInvalida::class);
        $servicio->crearParaRol('viaje.salida', 'GERENTE', $this->admin);
    }

    public function test_t06_t08_envio_de_prueba_solo_a_personas_de_prueba_y_simulado(): void
    {
        $llamadas = DB::table('ia.llamadas')->count();
        $prueba = $this->crearPersona(['nombre' => 'Tester Ficticio']);
        $this->crearIdentidad($prueba);
        $real = $this->crearPersona(['nombre' => 'No Prueba', 'es_prueba' => false]);
        $this->crearIdentidad($real);

        Livewire::test(EditarPlantilla::class, ['record' => $this->plantilla])
            ->assertActionVisible('prueba')
            ->callAction('prueba', ['persona_id' => $prueba])
            ->assertHasNoActionErrors()
            ->assertNotified('Mensaje de prueba encolado');

        $m = DB::table('notif.mensajes_salida')->where('persona_id', $prueba)->first();
        $this->assertTrue((bool) $m->es_prueba);
        $this->assertSame('pendiente', $m->estado);
        $this->assertStringStartsWith(ServicioPlantillas::PREFIJO_PRUEBA.'🚛 SALIDA DE CAMIÓN', $m->cuerpo);
        $this->assertSame((int) $m->id, app(ServicioPlantillas::class)->enviarPrueba((int) $m->plantilla_version_id, $prueba, $this->admin),
            'un doble clic no encola otra prueba');
        $this->assertSame(1, DB::table('notif.mensajes_salida')->where('persona_id', $prueba)->count());

        try {
            app(ServicioPlantillas::class)->enviarPrueba((int) $m->plantilla_version_id, $real, $this->admin);
            $this->fail('Solo personas de prueba');
        } catch (PlantillaInvalida $e) {
            $this->assertStringContainsString('persona activa marcada como de prueba', $e->getMessage());
        }
        $this->assertFalse(DB::table('notif.mensajes_salida')->where('persona_id', $real)->exists());

        // la cola lo entrega en dry_run y n8n informa «simulado»
        $cola = app(ServicioCola::class);
        $r = $cola->reclamar();
        $this->assertSame('dry_run', $r['modo']);
        $reclamado = collect($r['mensajes'])->firstWhere('id', (int) $m->id);
        $cola->registrarResultado((int) $m->id, 'simulado', $reclamado['intento']);
        $this->assertSame('simulado', DB::table('notif.mensajes_salida')->where('id', $m->id)->value('estado'));
        $this->assertSame($llamadas, DB::table('ia.llamadas')->count(), 'CA-T08: sin IA');
    }

    public function test_permisos_por_accion(): void
    {
        // solo envío de prueba: ve la pantalla, pero no guarda ni publica
        $probador = $this->crearPersona();
        $this->permisoExplicito($probador, 'panel.acceso', 'permitir');
        $this->permisoExplicito($probador, 'panel.plantillas.prueba', 'permitir');
        $this->flushSession();
        $this->actingAs($this->usuario($probador));
        $this->get('/plantillas')->assertOk();
        $versiones = $this->versiones()->count();
        Livewire::test(EditarPlantilla::class, ['record' => $this->plantilla])
            ->assertActionHidden('publicar')
            ->assertActionVisible('prueba')
            ->fillForm(['cuerpo' => '🚛 {{placa}}'])
            ->call('save')
            ->assertHasFormErrors(['cuerpo']);
        $this->assertSame($versiones, $this->versiones()->count());
        try {
            app(ServicioPlantillas::class)->guardarBorrador($this->plantilla, '{{placa}}', null, null, $probador);
            $this->fail('Sin panel.plantillas.editar');
        } catch (PlantillaInvalida $e) {
            $this->assertStringContainsString('panel.plantillas.editar', $e->getMessage());
        }

        // sin ningún permiso de plantillas: prohibido
        $jefe = $this->crearPersona();
        $this->asignarRol($jefe, 'JEFE_FUNDO', $this->fundo);
        $this->flushSession();
        $this->actingAs($this->usuario($jefe));
        $this->get('/plantillas')->assertForbidden();
        $this->get("/plantillas/{$this->plantilla}/editar")->assertForbidden();
    }
}
