<?php

namespace Tests\Feature;

use App\Dominio\Parametros\ServicioParametros;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\EscenarioLlegada;
use Tests\TestCase;

/**
 * Seguimiento y cierre automático con reloj simulado (CA-G01–G09). Valores por defecto: estimado 180 min,
 * tolerancia 30, recordatorios cada 30 min (máx. 3), alerta a los 60 min en LLEGADA_PENDIENTE, cierre a las 12 h.
 * Salida 08:59 → pendiente 12:29, alerta 13:29, cierre 20:59.
 */
class SeguimientoTest extends TestCase
{
    use DatabaseTransactions, EscenarioLlegada;

    private int $jefe;

    private object $v;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararLlegadas();
        $this->jefe = $this->crearPersona(['nombre' => 'Jefe Prueba']);
        $this->asignarRol($this->jefe, 'JEFE_FUNDO', $this->fundo);
        $this->crearIdentidad($this->jefe);
        $this->suscribir($this->jefe, ['viaje.alerta_demora', 'viaje.cierre_automatico']);
        // horario amplio para que la programación de la cola no interfiera (CA-G07 lo prueba aparte)
        $this->parametro('notificaciones.horario', ['inicio' => '00:00', 'fin' => '23:59']);
    }

    protected function tearDown(): void
    {
        $this->limpiarMedia();
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function parametro(string $clave, mixed $valor, array $alcance = []): void
    {
        app(ServicioParametros::class)->guardar($clave, $valor, $alcance);
    }

    private function a(string $hora, ?string $fecha = '2026-11-28'): array
    {
        $this->reloj("{$fecha} {$hora}");

        return $this->tarea()->assertOk()->json();
    }

    private function fila(): object
    {
        return DB::table('transporte.viajes')->where('id', $this->v->id)->first();
    }

    private function cuenta(string $tipo): int
    {
        return DB::table('notif.mensajes_salida')->where('tipo_codigo', $tipo)->count();
    }

    public function test_ca_g01_pasa_a_llegada_pendiente_al_vencer_estimado_mas_tolerancia(): void
    {
        $this->v = $this->salida();
        $this->assertSame('2026-11-28 12:29', CarbonImmutable::parse($this->fila()->proximo_seguimiento_en)->setTimezone('America/Lima')->format('Y-m-d H:i'));
        $this->a('12:28');
        $this->assertSame('EN_TRANSITO', $this->fila()->estado);
        $r = $this->a('12:29');
        $this->assertSame(['estado' => 'ok', 'resumen' => ['a_pendiente' => 1, 'recordatorios' => 1, 'alertas' => 0, 'cierres' => 0, 'fotos_liberadas' => 0, 'descargas_fallidas' => 0, 'errores' => 0]], $r);
        $this->assertSame('LLEGADA_PENDIENTE', $this->fila()->estado);
        $this->assertSame('CAMBIO_ESTADO', DB::table('transporte.viaje_historial')->where('viaje_id', $this->v->id)->orderByDesc('id')->value('accion'));
    }

    public function test_ca_g02_g03_recordatorios_con_intervalo_y_maximo_y_una_sola_alerta(): void
    {
        $this->v = $this->salida();
        $this->a('12:29');
        $version = (int) $this->fila()->version;
        $this->a('12:40');
        $this->assertSame(1, $this->cuenta('viaje.recordatorio'));
        $this->a('12:59');
        $this->assertSame(2, $this->cuenta('viaje.recordatorio'));
        $this->a('13:29');
        $this->assertSame([3, 1], [$this->cuenta('viaje.recordatorio'), $this->cuenta('viaje.alerta_demora')]);
        $this->a('13:59');
        $this->a('15:00');
        $this->assertSame([3, 1], [$this->cuenta('viaje.recordatorio'), $this->cuenta('viaje.alerta_demora')]);
        $this->assertSame($version, (int) $this->fila()->version);   // recordatorios y alerta no crean versiones
        $this->assertStringContainsString('Recordatorio 3', DB::table('notif.mensajes_salida')->where('tipo_codigo', 'viaje.recordatorio')->orderByDesc('id')->value('cuerpo'));
        $this->assertStringContainsString('90 min', DB::table('notif.mensajes_salida')->where('tipo_codigo', 'viaje.alerta_demora')->value('cuerpo'));
        $this->assertSame([$this->conductor], DB::table('notif.mensajes_salida')->where('tipo_codigo', 'viaje.recordatorio')->distinct()->pluck('persona_id')->map(fn ($p) => (int) $p)->all());
    }

    public function test_ca_g04_cierre_automatico_sin_hora_de_llegada(): void
    {
        $this->v = $this->salida();
        $this->a('12:29');
        $this->a('20:58');
        $this->assertSame('LLEGADA_PENDIENTE', $this->fila()->estado);
        $this->a('20:59');
        $f = $this->fila();
        $this->assertSame(['CERRADO_AUTOMATICAMENTE', 'tiempo_maximo', null, null, null],
            [$f->estado, $f->cierre_motivo, $f->llegada_en, $f->tiempo_traslado_min, $f->proximo_seguimiento_en]);
        $this->assertSame(1, $this->cuenta('viaje.cierre_automatico'));
        $this->assertStringContainsString('Sin evidencia en 12 h', $this->bandeja($this->jefe)->firstWhere('tipo_codigo', 'viaje.cierre_automatico')->cuerpo);

        // una foto después del cierre queda como evidencia tardía, no confirma la llegada
        $this->foto('2026-11-28 21:30')->assertJson(['estado' => 'tardia']);
        $this->assertSame('CERRADO_AUTOMATICAMENTE', $this->fila()->estado);
    }

    public function test_ca_g05_ejecutar_dos_veces_no_duplica_nada(): void
    {
        $this->v = $this->salida();
        foreach (['12:29', '13:29', '20:59'] as $h) {
            $this->a($h);
            $antes = DB::table('notif.mensajes_salida')->count();
            $this->a($h)['resumen'];
            $this->assertSame($antes, DB::table('notif.mensajes_salida')->count(), $h);
        }
        $this->assertSame([2, 1, 1], [$this->cuenta('viaje.recordatorio'), $this->cuenta('viaje.alerta_demora'), $this->cuenta('viaje.cierre_automatico')]);
        $this->assertSame(1, DB::table('transporte.viaje_historial')->where('viaje_id', $this->v->id)->where('valor_nuevo', 'CERRADO_AUTOMATICAMENTE')->count());
    }

    public function test_ca_g06_parametros_por_ruta_destino_y_fundo(): void
    {
        $ruta = (int) DB::table('transporte.rutas')->insertGetId(['fundo_id' => $this->fundo, 'destino_id' => $this->destino, 'tiempo_estimado_min' => 60]);
        $this->parametro('seguimiento.tolerancia_min', 0, ['ruta' => $ruta]);
        $this->parametro('seguimiento.tolerancia_min', 15, ['fundo' => $this->fundo]);   // la ruta tiene precedencia
        $this->parametro('seguimiento.recordatorios_max', 1, ['destino' => $this->destino]);
        $this->parametro('seguimiento.cierre_tras_h', 5, ['fundo' => $this->fundo]);
        $this->v = $this->salida();
        $this->assertSame($ruta, (int) $this->fila()->ruta_id);

        $this->a('09:59');
        $this->assertSame('LLEGADA_PENDIENTE', $this->fila()->estado);   // 08:59 + 60 + 0
        $this->a('10:29');
        $this->a('10:59');
        $this->assertSame(1, $this->cuenta('viaje.recordatorio'));         // máximo del destino
        $this->a('13:59');
        $this->assertSame('CERRADO_AUTOMATICAMENTE', $this->fila()->estado);   // 5 h del fundo
    }

    public function test_ca_g07_fuera_del_horario_se_programa_para_el_siguiente(): void
    {
        $this->parametro('notificaciones.horario', ['inicio' => '06:00', 'fin' => '12:00']);
        $this->v = $this->salida();
        $this->a('12:29');
        $m = DB::table('notif.mensajes_salida')->where('tipo_codigo', 'viaje.recordatorio')->first();
        $this->assertSame('2026-11-29 06:00', CarbonImmutable::parse($m->programado_para)->setTimezone('America/Lima')->format('Y-m-d H:i'));
    }

    public function test_ca_g08_automatizacion_desactivada_global_o_por_fundo(): void
    {
        $this->v = $this->salida();
        $this->parametro('automatizacion.seguimiento.activa', false);
        $this->assertSame(['estado' => 'omitida'], $this->a('12:29'));
        $this->assertSame('EN_TRANSITO', $this->fila()->estado);

        $this->parametro('automatizacion.seguimiento.activa', true);
        $this->parametro('automatizacion.seguimiento.activa', false, ['fundo' => $this->fundo]);
        $this->a('21:00');
        $this->assertSame('EN_TRANSITO', $this->fila()->estado);
        $this->assertSame(0, DB::table('notif.mensajes_salida')->whereIn('tipo_codigo', ['viaje.recordatorio', 'viaje.alerta_demora', 'viaje.cierre_automatico'])->count());
    }

    public function test_ca_g09_sin_ejecuciones_abiertas_ni_ia_y_sin_numero_solo_alerta_y_cierre(): void
    {
        $this->v = $this->salida();
        DB::table('transporte.conductores')->where('licencia', 'F43099008')->update(['persona_id' => null]);   // RN-6.7
        $this->a('12:29');
        $this->a('13:29');
        $this->a('20:59');
        $this->assertSame([0, 1, 1], [$this->cuenta('viaje.recordatorio'), $this->cuenta('viaje.alerta_demora'), $this->cuenta('viaje.cierre_automatico')]);
        $this->assertSame(0, DB::table('ia.llamadas')->count());
        $this->assertSame(0, DB::table('core.tareas_ejecuciones')->where('estado', 'en_curso')->count());
        $this->assertSame(3, DB::table('core.tareas_ejecuciones')->where('tarea', 'seguimiento')->where('estado', 'ok')->count());
    }

    public function test_una_llegada_detiene_el_seguimiento(): void
    {
        $this->v = $this->salida();
        $this->a('12:29');
        $this->foto('2026-11-28 12:45')->assertJson(['estado' => 'asociada']);
        $this->a('13:29');
        $this->a('20:59');
        $this->assertSame([1, 0, 0], [$this->cuenta('viaje.recordatorio'), $this->cuenta('viaje.alerta_demora'), $this->cuenta('viaje.cierre_automatico')]);
        $this->assertSame('LLEGADA_CONFIRMADA', $this->fila()->estado);
    }
}
