<?php

namespace Tests\Feature;

use App\Dominio\Cola\ServicioCola;
use Illuminate\Support\Facades\DB;
use Tests\DatosDePrueba;
use Tests\TestCase;

/**
 * CA-K05: dos despachadores simultáneos nunca reclaman el mismo mensaje.
 * Usa dos conexiones reales: la primera reclama dentro de una transacción abierta (filas bloqueadas) y la segunda
 * reclama al mismo tiempo. Los datos se confirman, así que se limpian al final (BD desechable).
 */
class ColaConcurrenciaTest extends TestCase
{
    use DatosDePrueba;

    /** @var list<int> */
    private array $ids = [];

    protected function tearDown(): void
    {
        DB::table('notif.mensajes_salida')->whereIn('id', $this->ids)->delete();
        parent::tearDown();
    }

    public function test_dos_despachadores_no_comparten_mensajes(): void
    {
        config(['database.connections.pgsql_b' => config('database.connections.pgsql')]);
        DB::table('notif.mensajes_salida')->whereIn('estado', ['pendiente', 'reintentar', 'enviando'])
            ->update(['estado' => 'cancelado']);

        $persona = $this->crearPersona();
        $identidad = $this->crearIdentidad($persona);
        for ($i = 0; $i < 6; $i++) {
            $this->ids[] = $this->encolar($persona, $identidad);
        }

        $cola = app(ServicioCola::class);
        DB::connection('pgsql')->beginTransaction();
        try {
            $primero = array_column($cola->reclamar('whatsapp', 4)['mensajes'], 'id');   // filas bloqueadas

            DB::setDefaultConnection('pgsql_b');
            $segundo = array_column($cola->reclamar('whatsapp', 4)['mensajes'], 'id');
        } finally {
            DB::setDefaultConnection('pgsql');
            DB::connection('pgsql')->commit();
        }

        $this->assertCount(4, $primero);
        $this->assertCount(2, $segundo, 'el segundo solo recibe lo que el primero no bloqueó');
        $this->assertSame([], array_intersect($primero, $segundo));
        $this->assertEqualsCanonicalizing($this->ids, array_merge($primero, $segundo));
    }
}
