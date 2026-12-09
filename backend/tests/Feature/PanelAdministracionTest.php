<?php

namespace Tests\Feature;

use App\Filament\Auth\Ingreso;
use App\Filament\Pages\MatrizPermisos;
use App\Filament\Pages\Parametros;
use App\Filament\Resources\Catalogos\Pages\GestionarFundo;
use App\Filament\Resources\Catalogos\Pages\GestionarVehiculo;
use App\Filament\Resources\Personas\Pages\CrearPersona;
use App\Filament\Resources\Personas\Pages\EditarPersona;
use App\Filament\Resources\Personas\Pages\ListarPersonas;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\DatosDePrueba;
use Tests\TestCase;

/** Pantallas del panel de administración (fase 3.4): acceso, permisos por pantalla y flujos principales. */
class PanelAdministracionTest extends TestCase
{
    use DatabaseTransactions, DatosDePrueba;

    private const RUTAS = ['/personas', '/roles-y-permisos', '/fundos', '/destinos', '/rutas', '/variedades',
        '/vehiculos', '/conductores', '/parametros'];

    private function usuario(int $personaId, string $clave = 'clave-de-prueba-larga'): User
    {
        $u = new User(['name' => 'Usuario Prueba', 'email' => 'prueba'.bin2hex(random_bytes(4)).'@ejemplo.test', 'password' => $clave]);
        $u->persona_id = $personaId;
        $u->activo = true;
        $u->save();

        return $u;
    }

    private function admin(): User
    {
        $p = $this->crearPersona(['nombre' => 'Admin Panel']);
        $this->asignarRol($p, 'ADMIN');

        return $this->usuario($p);
    }

    private function rutaDe(string $recurso): string
    {
        return parse_url($recurso::getUrl(), PHP_URL_PATH);
    }

    public function test_p01_bloqueo_tras_cinco_intentos_fallidos(): void
    {
        $u = $this->admin();
        RateLimiter::clear(Ingreso::claveBloqueo($u->email));

        for ($i = 1; $i <= 5; $i++) {
            RateLimiter::clear('livewire-rate-limiter:'.sha1(Ingreso::class.'|authenticate|127.0.0.1'));   // límite por IP aparte
            Livewire::test(Ingreso::class)->fillForm(['email' => $u->email, 'password' => 'incorrecta'])
                ->call('authenticate')->assertHasFormErrors(['email']);
        }
        RateLimiter::clear('livewire-rate-limiter:'.sha1(Ingreso::class.'|authenticate|127.0.0.1'));
        Livewire::test(Ingreso::class)->fillForm(['email' => $u->email, 'password' => 'clave-de-prueba-larga'])
            ->call('authenticate')->assertNotified('Cuenta bloqueada temporalmente');
        $this->assertGuest();

        RateLimiter::clear(Ingreso::claveBloqueo($u->email));
        Livewire::test(Ingreso::class)->fillForm(['email' => $u->email, 'password' => 'clave-de-prueba-larga'])
            ->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($u);
    }

    public function test_p02_cada_pantalla_exige_su_permiso(): void
    {
        $admin = $this->admin();
        foreach (self::RUTAS as $ruta) {
            $this->actingAs($admin)->get($ruta)->assertOk();
        }

        // jefe de fundo: entra al panel, pero no a la administración
        $jefe = $this->crearPersona();
        $this->asignarRol($jefe, 'JEFE_FUNDO', $this->crearFundo('PRC_P02'));
        $u = $this->usuario($jefe);
        $this->flushSession();   // AuthenticateSession cierra la sesión si cambia el usuario dentro de la misma sesión
        $this->actingAs($u)->get('/')->assertOk();
        foreach (self::RUTAS as $ruta) {
            $this->actingAs($u)->get($ruta)->assertForbidden();
        }

        // un permiso explícito abre solo su pantalla
        $this->permisoExplicito($jefe, 'panel.catalogos', 'permitir');
        $this->actingAs($u)->get('/fundos')->assertOk();
        $this->actingAs($u)->get('/personas')->assertForbidden();
        $this->actingAs($u)->get('/parametros')->assertForbidden();
    }

    public function test_p03_alta_de_persona_desde_el_formulario(): void
    {
        $this->actingAs($this->admin());
        $fundo = $this->crearFundo('PRC_P03');

        Livewire::test(CrearPersona::class)
            ->fillForm([
                'nombre' => 'Jefa Prueba',
                'activo' => true,
                'es_prueba' => true,
                'numeros' => [['numero' => '+51 900 000 081', 'es_destino' => true]],
                'roles' => [['rol' => 'JEFE_FUNDO', 'fundo_id' => $fundo, 'vigente_hasta' => null]],
                'permisos' => [],
                'suscripciones' => [['tipo_codigo' => 'viaje.salida', 'fundo_id' => $fundo]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $id = DB::table('iam.personas')->where('nombre', 'Jefa Prueba')->value('id');
        $this->assertSame('51900000081', DB::table('iam.identidades')->where('persona_id', $id)->value('identificador'));
        $this->assertTrue(DB::table('notif.suscripciones')->where('persona_id', $id)->where('tipo_codigo', 'viaje.salida')->exists());

        // CA-P04 en el formulario: el número duplicado se rechaza con el error junto al campo
        Livewire::test(CrearPersona::class)
            ->fillForm(['nombre' => 'Otra Persona', 'numeros' => [['numero' => '51900000081', 'es_destino' => true]]])
            ->call('create')
            ->assertHasFormErrors(['numeros'])
            ->assertNotified('No se guardó');

        // edición: el formulario se llena con números, roles y suscripciones, y muestra actividad
        Livewire::test(EditarPersona::class, ['record' => $id])
            ->assertSchemaStateSet(['nombre' => 'Jefa Prueba'])
            ->assertSee('Actividad')
            ->fillForm(['nombre' => 'Jefa Renombrada'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Jefa Renombrada', DB::table('iam.personas')->where('id', $id)->value('nombre'));
        $this->assertSame(1, DB::table('iam.persona_roles')->where('persona_id', $id)->count());
    }

    public function test_p11_desde_el_formulario_no_se_cambian_los_roles_propios(): void
    {
        $u = $this->admin();
        $this->actingAs($u);

        Livewire::test(EditarPersona::class, ['record' => $u->persona_id])
            ->fillForm(['roles' => [['rol' => 'GERENTE', 'fundo_id' => null, 'vigente_hasta' => null]]])
            ->call('save')
            ->assertNotified('No se guardó');
        $this->assertSame(['ADMIN'], DB::table('iam.persona_roles')->where('persona_id', $u->persona_id)->pluck('rol')->all());
    }

    public function test_catalogos_y_matriz_desde_el_panel(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(GestionarFundo::class)
            ->callAction('create', ['codigo' => 'nuevo fundo', 'nombre' => 'Fundo Nuevo', 'alias' => ['NF'], 'prefijo_viaje' => 'nfx', 'activo' => true])
            ->assertHasNoActionErrors();
        $this->assertSame('NFX', DB::table('transporte.fundos')->where('codigo', 'NUEVO_FUNDO')->value('prefijo_viaje'));

        Livewire::test(GestionarVehiculo::class)->callAction('create', ['placa' => 'zz9 999', 'marca' => 'jac', 'activo' => true]);
        Livewire::test(GestionarVehiculo::class)->callAction('create', ['placa' => 'ZZ9-999', 'activo' => true])
            ->assertNotified('No se guardó');
        $this->assertSame(1, DB::table('transporte.vehiculos')->where('placa', 'ZZ9999')->count());

        $registrador = $this->crearPersona();
        $this->asignarRol($registrador, 'REGISTRADOR');
        Livewire::test(MatrizPermisos::class)->assertOk()->assertSee('viaje.registrar');
        $this->assertTrue(DB::table('iam.rol_permisos')->where('rol', 'REGISTRADOR')->where('permiso', 'viaje.registrar')->exists());
    }

    public function test_p08_parametros_por_alcance_desde_el_panel(): void
    {
        $this->actingAs($this->admin());
        $fundo = $this->crearFundo('PRC_P08');

        Livewire::test(Parametros::class)->assertOk()->assertSee('seguimiento.tolerancia_min')
            ->callTableAction('cambiar', 'seguimiento.tolerancia_min', ['alcance' => 'fundo', 'fundo_id' => $fundo, 'valor' => '45'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('45', DB::table('config.parametros')->where('clave', 'seguimiento.tolerancia_min')->where('fundo_id', $fundo)->value('valor'));

        Livewire::test(Parametros::class)
            ->callTableAction('cambiar', 'seguimiento.tolerancia_min', ['alcance' => 'global', 'valor' => '999999'])
            ->assertHasTableActionErrors(['valor']);   // el rango (0–600) se aplica en el formulario
        $this->assertSame(30, app(\App\Dominio\Parametros\ServicioParametros::class)->valor('seguimiento.tolerancia_min'));
    }

    public function test_p10_pantallas_responsivas(): void
    {
        $admin = $this->admin();
        foreach (['/personas', '/personas/crear', '/roles-y-permisos', '/parametros', '/fundos'] as $ruta) {
            $html = $this->actingAs($admin)->get($ruta)->assertOk()->getContent();
            $this->assertStringContainsString('name="viewport"', $html, $ruta);
            $this->assertStringContainsString('width=device-width', $html, $ruta);
        }
    }
}
