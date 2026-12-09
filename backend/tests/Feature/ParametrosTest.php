<?php

namespace Tests\Feature;

use App\Dominio\Parametros\ParametroInvalido;
use App\Dominio\Parametros\ServicioParametros;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\DatosDePrueba;
use Tests\TestCase;

/** Parámetros con alcance (ADR-012) y auditoría de cambios (CA-K08). */
class ParametrosTest extends TestCase
{
    use DatabaseTransactions, DatosDePrueba;

    private ServicioParametros $parametros;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parametros = app(ServicioParametros::class);
        DB::table('config.parametros')->where('clave', 'seguimiento.recordatorios_max')->delete();
    }

    public function test_valor_por_defecto_global_y_por_fundo(): void
    {
        $fundo = $this->crearFundo('PRUEBA_P');
        $this->assertSame(3, $this->parametros->valor('seguimiento.recordatorios_max'));

        $this->parametros->guardar('seguimiento.recordatorios_max', 5);
        $this->assertSame(5, $this->parametros->valor('seguimiento.recordatorios_max', $fundo));

        $this->parametros->guardar('seguimiento.recordatorios_max', '2', ['fundo' => $fundo]);
        $this->assertSame(2, $this->parametros->valor('seguimiento.recordatorios_max', $fundo));
        $this->assertSame(5, $this->parametros->valor('seguimiento.recordatorios_max'));
    }

    public function test_todo_cambio_queda_auditado_con_antes_y_despues(): void
    {
        $actor = $this->crearPersona();

        $this->parametros->guardar('seguimiento.recordatorios_max', 4, [], $actor, 'panel', '127.0.0.1');
        $this->parametros->guardar('seguimiento.recordatorios_max', 6, [], $actor, 'panel', '127.0.0.1');
        $this->parametros->restablecer('seguimiento.recordatorios_max', [], $actor);

        $registros = DB::table('core.audit_log')->where('entidad_id', 'seguimiento.recordatorios_max@global')
            ->orderBy('id')->get();

        $this->assertCount(3, $registros);
        $this->assertSame(['parametro.cambiar', 'parametro.cambiar', 'parametro.restablecer'], $registros->pluck('accion')->all());
        $this->assertNull($registros[0]->antes);
        $this->assertSame(['valor' => 4], json_decode($registros[0]->despues, true));
        $this->assertSame(['valor' => 4], json_decode($registros[1]->antes, true));
        $this->assertSame(['valor' => 6], json_decode($registros[1]->despues, true));
        $this->assertSame(['valor' => 6], json_decode($registros[2]->antes, true));
        $this->assertNull($registros[2]->despues);
        $this->assertSame($actor, (int) $registros[0]->actor_id);
        $this->assertSame('127.0.0.1', $registros[0]->ip);
        $this->assertSame(3, $this->parametros->valor('seguimiento.recordatorios_max'), 'vuelve al valor por defecto');
    }

    public function test_rechaza_tipo_rango_y_alcance_invalidos(): void
    {
        $fundo = $this->crearFundo('PRUEBA_Q');
        $casos = [
            fn () => $this->parametros->guardar('seguimiento.recordatorios_max', 'tres'),
            fn () => $this->parametros->guardar('seguimiento.recordatorios_max', 999),
            fn () => $this->parametros->guardar('ia.presupuesto.mensual_usd', 25),          // tope de USD 20
            fn () => $this->parametros->guardar('cola.lote', 5, ['fundo' => $fundo]),        // solo global
            fn () => $this->parametros->guardar('seguimiento.recordatorios_max', 2, ['fundo' => $fundo, 'ruta' => 1]),
            fn () => $this->parametros->guardar('parametro.inexistente', 1),
        ];
        foreach ($casos as $i => $caso) {
            try {
                $caso();
                $this->fail("El caso {$i} debía rechazarse");
            } catch (ParametroInvalido) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, DB::table('core.audit_log')->where('accion', 'parametro.cambiar')
            ->where('entidad_id', 'like', 'cola.lote%')->count(), 'un rechazo no deja auditoría');
    }

    public function test_tipos_booleano_hora_y_json(): void
    {
        $this->assertTrue($this->parametros->guardar('automatizacion.seguimiento.activa', 'true'));
        $this->assertSame([30, 60], $this->parametros->guardar('cola.backoff_s', '[30, 60]'));
        foreach (['[-5]', '["x"]', '{"a": 1}', '[]', '[0, 30]'] as $malo) {
            try {
                $this->parametros->guardar('cola.backoff_s', $malo);
                $this->fail("Debía rechazar {$malo}");
            } catch (ParametroInvalido) {
            }
        }
        $this->expectException(ParametroInvalido::class);
        $this->parametros->guardar('cola.backoff_s', 'no es json');
    }
}
