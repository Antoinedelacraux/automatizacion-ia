<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DatosDePrueba;
use Tests\TestCase;

/** Acceso al panel: requiere sesión y el permiso panel.acceso de la persona vinculada. */
class PanelAccesoTest extends TestCase
{
    use DatabaseTransactions, DatosDePrueba;

    private function usuario(?int $personaId, bool $activo = true): User
    {
        $u = new User(['name' => 'Usuario Prueba', 'email' => 'prueba'.bin2hex(random_bytes(4)).'@ejemplo.test',
            'password' => 'clave-de-prueba-larga']);
        $u->persona_id = $personaId;
        $u->activo = $activo;
        $u->save();

        return $u;
    }

    public function test_sin_sesion_redirige_al_login(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Control de camiones');
    }

    public function test_administrador_entra(): void
    {
        $p = $this->crearPersona();
        $this->asignarRol($p, 'ADMIN');

        $this->actingAs($this->usuario($p))->get('/')->assertOk();
    }

    public function test_sin_permiso_sin_persona_o_inactivo_no_entra(): void
    {
        $registrador = $this->crearPersona();
        $this->asignarRol($registrador, 'REGISTRADOR');
        $this->actingAs($this->usuario($registrador))->get('/')->assertForbidden();

        $this->actingAs($this->usuario(null))->get('/')->assertForbidden();

        $admin = $this->crearPersona();
        $this->asignarRol($admin, 'ADMIN');
        $this->actingAs($this->usuario($admin, activo: false))->get('/')->assertForbidden();
    }

    public function test_el_sitio_interno_no_sirve_el_panel(): void
    {
        $this->withServerVariables(['AP_VHOST' => 'interno'])->get('/login')->assertNotFound();
        $this->withServerVariables(['AP_VHOST' => 'interno'])->get('/')->assertNotFound();
    }

    public function test_la_api_interna_no_se_sirve_por_el_puerto_del_panel(): void
    {
        $this->getJson('/interno/salud')->assertNotFound();
    }
}
