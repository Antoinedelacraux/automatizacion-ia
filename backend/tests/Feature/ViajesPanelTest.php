<?php

namespace Tests\Feature;

use App\Filament\Resources\Viajes\Pages\CorregirViaje;
use App\Filament\Resources\Viajes\Pages\ListarViajes;
use App\Filament\Resources\Viajes\RelationManagers\LotesRelationManager;
use App\Models\User;
use App\Models\Viaje;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\EscenarioSalida;
use Tests\TestCase;

/** Correcciones desde el panel (fase 3.6, CA-N15) con las mismas reglas, historial y notificaciones que WhatsApp. */
class ViajesPanelTest extends TestCase
{
    use DatabaseTransactions, EscenarioSalida;

    private int $jefe;

    private int $suscriptorCorrecciones;

    private string $viaje;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->enviar(self::MENSAJE_EJEMPLO)->assertJson(['motivo' => 'registrado']);
        $this->viaje = $this->viajePorPlaca('F9J813')->id;
        $this->serverVariables = [];   // enviar() apunta al host interno; el panel va por el host del panel

        $this->jefe = $this->crearPersona(['nombre' => 'Jefe Panel']);
        $this->asignarRol($this->jefe, 'JEFE_FUNDO', $this->fundo);
        $this->actingAs($this->usuario($this->jefe));

        $this->suscriptorCorrecciones = $this->crearPersona(['nombre' => 'Gerente Fundo']);
        $this->asignarRol($this->suscriptorCorrecciones, 'JEFE_FUNDO', $this->fundo);
        $this->crearIdentidad($this->suscriptorCorrecciones);
        foreach (['viaje.correccion', 'viaje.cancelacion'] as $tipo) {
            DB::table('notif.suscripciones')->insert(['persona_id' => $this->suscriptorCorrecciones, 'tipo_codigo' => $tipo, 'fundo_id' => null]);
        }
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

    private function fila(): object
    {
        return DB::table('transporte.viajes')->where('id', $this->viaje)->first();
    }

    private function lotes(): \Illuminate\Support\Collection
    {
        return DB::table('transporte.viaje_lotes')->where('viaje_id', $this->viaje)->where('eliminado', false)->orderBy('orden')->get();
    }

    private function relacionLotes(): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(LotesRelationManager::class, ['ownerRecord' => Viaje::find($this->viaje), 'pageClass' => CorregirViaje::class]);
    }

    public function test_n15_correccion_desde_el_panel_con_el_mismo_historial_y_notificaciones(): void
    {
        $this->get('/viajes')->assertOk()->assertSee('PRC-261128-001');
        $this->get("/viajes/{$this->viaje}/corregir")->assertOk()->assertSee('F9J-813');

        Livewire::test(CorregirViaje::class, ['record' => $this->viaje])
            ->fillForm(['placa' => 'B67-910', 'ganchos' => 3, 'nota' => 'Placa mal digitada'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Cambios aplicados');

        $v = $this->fila();
        $this->assertSame(['B67910', 3, 'PRC-261128-001'], [$v->placa_informada, (int) $v->ganchos, $v->codigo]);
        $h = DB::table('transporte.viaje_historial')->where('viaje_id', $this->viaje)->where('accion', 'EDITAR_CAMPO')->orderBy('id')->get();
        $this->assertSame(['placa', 'ganchos'], $h->pluck('campo')->all());
        $this->assertSame(['panel'], $h->pluck('canal')->unique()->values()->all());
        $this->assertSame([$this->jefe], $h->pluck('actor_id')->unique()->values()->all());
        $this->assertSame('Panel: Placa mal digitada', $h[0]->mensaje_texto);

        $op = DB::table('transporte.operaciones')->where('viaje_id', $this->viaje)->first();
        $this->assertSame(['aplicada', 'panel', 'panel'], [$op->estado, $op->canal, $op->interpretado_por]);
        $this->assertSame(1, DB::table('core.audit_log')->where('accion', 'viaje.corregir')->where('actor_id', $this->jefe)->count());

        $aviso = $this->bandeja($this->suscriptorCorrecciones)->where('tipo_codigo', 'viaje.correccion');
        $this->assertCount(1, $aviso);
        $this->assertStringContainsString('Placa: F9J-813 → B67-910', $aviso->first()->cuerpo);
        $this->assertStringContainsString('Ganchos: 0 → 3', $aviso->first()->cuerpo);
        $this->assertStringContainsString('Corregido por: Jefe Panel', $aviso->first()->cuerpo);
        $this->assertCount(0, $this->bandeja($this->jefe));   // el autor no recibe su propia corrección
    }

    public function test_el_panel_corrige_fuera_de_la_ventana_de_whatsapp(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:00:00', 'America/Lima'));
        Livewire::test(CorregirViaje::class, ['record' => $this->viaje])
            ->fillForm(['fecha_salida' => '2026-11-28 08:40:00', 'nota' => 'Hora real según la garita'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('08:40', CarbonImmutable::parse($this->fila()->fecha_salida)->setTimezone('America/Lima')->format('H:i'));
    }

    public function test_valor_invalido_junto_al_campo_y_conflicto_de_version(): void
    {
        Livewire::test(CorregirViaje::class, ['record' => $this->viaje])
            ->fillForm(['placa' => 'XX', 'nota' => 'Prueba de placa'])
            ->call('save')
            ->assertHasFormErrors(['placa']);

        $pagina = Livewire::test(CorregirViaje::class, ['record' => $this->viaje]);
        $this->enviar('CORREGIR F9J-813 COBERTORES 12')->assertJson(['motivo' => 'aplicada']);   // otro cambia el viaje
        $this->serverVariables = [];
        $pagina->fillForm(['ganchos' => 5, 'nota' => 'Corrección tardía'])
            ->call('save')
            ->assertNotified('El viaje cambió mientras editabas');
        $this->assertSame([0, 12], [(int) $this->fila()->ganchos, (int) $this->fila()->cobertores]);
        $this->assertSame(0, DB::table('transporte.operaciones')->where('actor_id', $this->jefe)->count());
    }

    public function test_lotes_editar_agregar_y_eliminar_con_las_reglas(): void
    {
        [$h5, $h8] = $this->lotes()->all();
        $this->relacionLotes()
            ->callTableAction('editar', $h5->id, ['jabas' => 350, 'nota' => 'Conteo en planta'])
            ->assertNotified('Cambios aplicados');
        $this->assertSame(450, (int) $this->fila()->total_jabas);

        $variedad = (int) DB::table('transporte.variedades')->value('id');
        $this->relacionLotes()
            ->callTableAction('agregar', data: ['lote_codigo' => 'H9', 'variedad_id' => $variedad, 'jabas' => 50, 'parihuelas' => 1, 'nota' => 'Faltó un lote']);
        $this->assertSame(['H5', 'H8', 'H9'], $this->lotes()->pluck('lote_codigo')->all());

        $this->relacionLotes()->callTableAction('eliminar', $h8->id, ['nota' => 'Lote duplicado']);
        $this->relacionLotes()->callTableAction('eliminar', $h5->id, ['nota' => 'Lote duplicado']);
        $solo = $this->lotes()->first();
        $this->relacionLotes()->callTableAction('eliminar', $solo->id, ['nota' => 'Lote duplicado'])
            ->assertNotified('No se aplicó');
        $this->assertSame(['H9'], $this->lotes()->pluck('lote_codigo')->all());   // RN-3.8
        $this->assertSame(3, DB::table('transporte.viaje_historial')->where('viaje_id', $this->viaje)
            ->whereIn('accion', ['AGREGAR_LOTE', 'ELIMINAR_LOTE'])->count());
    }

    public function test_cancelar_desde_el_panel_y_luego_no_se_edita(): void
    {
        Livewire::test(CorregirViaje::class, ['record' => $this->viaje])
            ->callAction('cancelar', ['motivo' => 'Camión averiado en la salida'])
            ->assertNotified('Viaje cancelado');
        $v = $this->fila();
        $this->assertSame(['CANCELADO', 'cancelacion'], [$v->estado, $v->cierre_motivo]);
        $this->assertStringContainsString('Motivo: Camión averiado en la salida',
            $this->bandeja($this->suscriptorCorrecciones)->firstWhere('tipo_codigo', 'viaje.cancelacion')->cuerpo);

        Livewire::test(CorregirViaje::class, ['record' => $this->viaje])
            ->assertActionHidden('cancelar')
            ->assertDontSee('Aplicar corrección');
        $this->relacionLotes()->assertTableActionHidden('editar', $this->lotes()->first()->id);
    }

    public function test_solo_los_viajes_de_los_fundos_con_permiso(): void
    {
        $otroFundo = $this->crearFundoCatalogo('OTRO', 'OTR');
        $ajeno = $this->crearPersona(['nombre' => 'Jefe Otro Fundo']);
        $this->asignarRol($ajeno, 'JEFE_FUNDO', $otroFundo);
        $this->flushSession();
        $this->actingAs($this->usuario($ajeno));

        $this->get('/viajes')->assertOk()->assertDontSee('PRC-261128-001');
        $this->get("/viajes/{$this->viaje}/corregir")->assertNotFound();
        Livewire::test(ListarViajes::class)->assertCanNotSeeTableRecords([Viaje::find($this->viaje)]);
    }
}
