<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\DatosDePrueba;
use Tests\TestCase;

/** CA-K01: la API interna exige token de servicio y solo responde por el puerto interno. */
class ApiInternaTest extends TestCase
{
    use DatabaseTransactions, DatosDePrueba;

    private string $token = 'token-de-prueba-0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config(['plataforma.interno.token' => $this->token, 'plataforma.interno.exigir_vhost' => true]);
        $this->withServerVariables(['AP_VHOST' => 'interno']);
    }

    public function test_sin_token_o_con_token_incorrecto_responde_401(): void
    {
        $this->getJson('/interno/salud')->assertStatus(401);
        $this->getJson('/interno/salud', ['Authorization' => 'Bearer otro-token'])->assertStatus(401);
        $this->postJson('/interno/salida/reclamar')->assertStatus(401);
    }

    public function test_token_configurado_vacio_o_corto_rechaza_todo(): void
    {
        config(['plataforma.interno.token' => '']);
        $this->getJson('/interno/salud', ['Authorization' => 'Bearer '])->assertStatus(401);

        config(['plataforma.interno.token' => 'corto']);
        $this->getJson('/interno/salud', ['Authorization' => 'Bearer corto'])->assertStatus(401);
    }

    public function test_por_el_puerto_del_panel_no_existe(): void
    {
        $this->withServerVariables(['AP_VHOST' => 'panel'])
            ->getJson('/interno/salud', ['Authorization' => "Bearer {$this->token}"])
            ->assertStatus(404);
        // un Host con el puerto interno no engaña a la API (SERVER_PORT viene del cliente)
        $this->withServerVariables(['AP_VHOST' => null])
            ->getJson('http://localhost:8080/interno/salud', ['Authorization' => "Bearer {$this->token}"])
            ->assertStatus(404);
    }

    public function test_salud_con_token_valido(): void
    {
        $this->getJson('/interno/salud', ['Authorization' => "Bearer {$this->token}"])
            ->assertOk()
            ->assertJsonPath('estado', 'ok')
            ->assertJsonPath('modos.whatsapp', 'dry_run')
            ->assertJsonPath('modos.ia', 'mock');
    }

    public function test_reclamar_y_resultado_por_http(): void
    {
        DB::table('notif.mensajes_salida')->whereIn('estado', ['pendiente', 'reintentar', 'enviando'])
            ->update(['estado' => 'cancelado']);
        $p = $this->crearPersona();
        $id = $this->encolar($p, $this->crearIdentidad($p));
        $auth = ['Authorization' => "Bearer {$this->token}"];

        $this->postJson('/interno/salida/reclamar', ['limite' => 5], $auth)
            ->assertOk()
            ->assertJsonPath('modo', 'dry_run')
            ->assertJsonPath('intervalo_ms', 4000)
            ->assertJsonPath('jitter_ms', 2000)
            ->assertJsonPath('mensajes.0.id', $id)
            ->assertJsonPath('mensajes.0.intento', 1);

        $this->postJson("/interno/salida/{$id}/resultado", ['estado' => 'inventado'], $auth)->assertStatus(422);
        $this->postJson("/interno/salida/{$id}/resultado", ['estado' => 'simulado'], $auth)->assertStatus(422);   // falta intento
        $this->postJson("/interno/salida/{$id}/resultado", ['estado' => 'enviado', 'intento' => 1], $auth)->assertStatus(422);   // falta provider_message_id
        $this->postJson("/interno/salida/{$id}/resultado", ['estado' => 'simulado', 'intento' => 1], $auth)
            ->assertOk()->assertJson(['aceptado' => true, 'estado' => 'simulado']);
        $this->postJson('/interno/salida/999999999/resultado', ['estado' => 'simulado', 'intento' => 1], $auth)->assertStatus(404);
    }
}
