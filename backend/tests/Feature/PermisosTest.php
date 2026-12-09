<?php

namespace Tests\Feature;

use App\Dominio\Permisos\EvaluadorPermisos;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\DatosDePrueba;
use Tests\TestCase;

/** CA-K02: denegar > permitir > rol, con alcance de fundo. */
class PermisosTest extends TestCase
{
    use DatabaseTransactions, DatosDePrueba;

    private EvaluadorPermisos $permisos;
    private int $fundoA;
    private int $fundoB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->permisos = app(EvaluadorPermisos::class);
        $this->fundoA = $this->crearFundo('PRUEBA_A');
        $this->fundoB = $this->crearFundo('PRUEBA_B');
    }

    public function test_rol_con_alcance_de_fundo(): void
    {
        $p = $this->crearPersona();
        $this->asignarRol($p, 'REGISTRADOR', $this->fundoA);

        $this->assertTrue($this->permisos->puede($p, 'viaje.registrar', $this->fundoA));
        $this->assertFalse($this->permisos->puede($p, 'viaje.registrar', $this->fundoB));
        $this->assertFalse($this->permisos->puede($p, 'viaje.registrar'), 'sin fundo solo valen reglas de todos los fundos');
        $this->assertFalse($this->permisos->puede($p, 'panel.acceso'), 'el registrador no entra al panel');
    }

    public function test_rol_de_todos_los_fundos(): void
    {
        $p = $this->crearPersona();
        $this->asignarRol($p, 'ADMIN');

        $this->assertTrue($this->permisos->puede($p, 'viaje.registrar', $this->fundoA));
        $this->assertTrue($this->permisos->puede($p, 'viaje.registrar', $this->fundoB));
        $this->assertTrue($this->permisos->puede($p, 'panel.acceso'));
    }

    public function test_denegar_gana_al_rol(): void
    {
        $p = $this->crearPersona();
        $this->asignarRol($p, 'REGISTRADOR', $this->fundoA);
        $this->permisoExplicito($p, 'viaje.registrar', 'denegar', $this->fundoA);

        $this->assertFalse($this->permisos->puede($p, 'viaje.registrar', $this->fundoA));
        $this->assertTrue($this->permisos->puede($p, 'viaje.corregir', $this->fundoA), 'solo se deniega ese permiso');
    }

    public function test_permitir_explicito_amplia_el_alcance(): void
    {
        $p = $this->crearPersona();
        $this->asignarRol($p, 'REGISTRADOR', $this->fundoA);
        $this->permisoExplicito($p, 'viaje.registrar', 'permitir', $this->fundoB);

        $this->assertTrue($this->permisos->puede($p, 'viaje.registrar', $this->fundoB));
    }

    public function test_denegar_de_todos_los_fundos_gana_a_permitir_especifico(): void
    {
        $p = $this->crearPersona();
        $this->permisoExplicito($p, 'viaje.registrar', 'permitir', $this->fundoB);
        $this->permisoExplicito($p, 'viaje.registrar', 'denegar');

        $this->assertFalse($this->permisos->puede($p, 'viaje.registrar', $this->fundoB));
    }

    public function test_persona_inactiva_rol_vencido_y_permiso_desconocido(): void
    {
        $inactiva = $this->crearPersona(['activo' => false]);
        $this->asignarRol($inactiva, 'ADMIN');
        $this->assertFalse($this->permisos->puede($inactiva, 'panel.acceso'));

        $vencido = $this->crearPersona();
        $this->asignarRol($vencido, 'ADMIN', null, ['vigente_desde' => '2026-01-01', 'vigente_hasta' => '2026-01-31']);
        $this->assertFalse($this->permisos->puede($vencido, 'panel.acceso'));

        $admin = $this->crearPersona();
        $this->asignarRol($admin, 'ADMIN');
        $this->assertFalse($this->permisos->puede($admin, 'permiso.inexistente'));
        $this->assertFalse($this->permisos->puede(999999999, 'panel.acceso'), 'persona inexistente');
    }

    public function test_permiso_sin_alcance_de_fundo_ignora_el_fundo(): void
    {
        $p = $this->crearPersona();
        $this->asignarRol($p, 'GERENTE', $this->fundoA);
        $tieneAcceso = DB::table('iam.rol_permisos')->where(['rol' => 'GERENTE', 'permiso' => 'panel.acceso'])->exists();

        $this->assertSame($tieneAcceso, $this->permisos->puede($p, 'panel.acceso'));
        $this->assertSame($tieneAcceso, $this->permisos->puede($p, 'panel.acceso', $this->fundoB));
    }
}
