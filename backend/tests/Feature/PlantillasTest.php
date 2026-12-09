<?php

namespace Tests\Feature;

use App\Dominio\Plantillas\MotorPlantillas;
use App\Dominio\Plantillas\PlantillaInvalida;
use App\Dominio\Plantillas\ServicioPlantillas;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Motor de plantillas: formato exacto (CA-K03), validación (CA-K04) y versiones (ADR-009). */
class PlantillasTest extends TestCase
{
    use DatabaseTransactions;

    /** Mensaje de salida tal como figura en los requerimientos (ejemplo del usuario). */
    private const ESPERADO = <<<'TXT'
🚛 SALIDA DE CAMIÓN
📅 Fecha: 28/11/2026
🕒 Hora: 08:59
🏡 Fundo: PROCOM
📍 Destino: SAFCO
🚘 Placa: F9J-813
Marca: JAC
👤 Conductor: Jaime Lionel Ruiz Qqueso
Licencia: F43099008
🍇 Detalle de carga
Lote: H5
Variedad: AUTUMN CRISP
Jabas: 400
Parihuelas: 8
Lote: H8
Variedad: AUTUMN CRISP
Jabas: 100
Parihuelas: 2
📊 TOTALES
Jabas: 500
Parihuelas: 10
Ganchos: 0
Cobertores: 10
TXT;

    private MotorPlantillas $motor;
    private ServicioPlantillas $plantillas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->motor = app(MotorPlantillas::class);
        $this->plantillas = app(ServicioPlantillas::class);
    }

    private function datosEjemplo(): array
    {
        return [
            'fecha_salida' => '28/11/2026', 'hora_salida' => '08:59', 'fundo' => 'PROCOM', 'destino' => 'SAFCO',
            'placa' => 'F9J-813', 'marca' => 'JAC', 'conductor' => 'Jaime Lionel Ruiz Qqueso', 'licencia' => 'F43099008',
            'lotes' => [
                ['lote' => 'H5', 'variedad' => 'AUTUMN CRISP', 'jabas' => 400, 'parihuelas' => 8],
                ['lote' => 'H8', 'variedad' => 'AUTUMN CRISP', 'jabas' => 100, 'parihuelas' => 2],
            ],
            'total_jabas' => 500, 'total_parihuelas' => 10, 'total_ganchos' => 0, 'total_cobertores' => 10,
        ];
    }

    public function test_la_plantilla_de_salida_publicada_produce_exactamente_el_mensaje_de_los_requerimientos(): void
    {
        $r = $this->plantillas->generar('viaje.salida', $this->datosEjemplo());

        $this->assertSame(self::ESPERADO, $r['texto']);
        $this->assertGreaterThan(0, $r['version_id']);
    }

    public function test_sin_escape_html_para_whatsapp(): void
    {
        $texto = $this->motor->renderizar('{{conductor}}', null, ['conductor' => "O'Brien & Hijos <SAC>"]);

        $this->assertSame("O'Brien & Hijos <SAC>", $texto);
    }

    public function test_no_ejecuta_closures_ni_objetos_en_los_datos(): void
    {
        $ejecutado = false;
        try {
            $this->motor->renderizar('{{placa}}', null, ['placa' => function () use (&$ejecutado) { $ejecutado = true; return 'X'; }]);
            $this->fail('Debía rechazar la closure');
        } catch (\InvalidArgumentException) {
        }
        $this->assertFalse($ejecutado);

        $this->expectException(\InvalidArgumentException::class);
        $this->motor->renderizar('{{#lotes}}{{lote}}{{/lotes}}', null, ['lotes' => [new \ArrayObject(['lote' => 'H5'])]]);
    }

    public function test_publicar_solo_acepta_borradores_y_es_idempotente(): void
    {
        $plantillaId = (int) DB::table('notif.plantillas')->where('tipo_codigo', 'viaje.salida')->value('id');
        $original = (int) DB::table('notif.plantillas')->where('id', $plantillaId)->value('version_publicada_id');
        $this->plantillas->publicar($original);   // ya publicada: no cambia nada
        $this->assertSame('publicada', DB::table('notif.plantilla_versiones')->where('id', $original)->value('estado'));

        $nueva = $this->plantillas->guardarBorrador($plantillaId, '{{placa}}');
        $this->plantillas->publicar($nueva);
        $this->expectException(PlantillaInvalida::class);
        $this->plantillas->publicar($original);   // archivada: hay que restaurarla
    }

    public function test_la_plantilla_por_defecto_es_valida(): void
    {
        $v = DB::table('notif.plantillas as p')->join('notif.plantilla_versiones as v', 'v.id', '=', 'p.version_publicada_id')
            ->where('p.tipo_codigo', 'viaje.salida')->first(['v.cuerpo', 'v.fragmento_lote']);

        $this->assertSame([], $this->motor->validar('viaje.salida', $v->cuerpo, $v->fragmento_lote));
    }

    public function test_rechaza_variables_fuera_del_catalogo_y_secciones_mal_formadas(): void
    {
        $casos = [
            'Placa: {{placa_inventada}}' => 'placa_inventada',
            '{{#lotes}}Lote: {{lote}}' => 'sin cerrar',
            '{{#lotes}}{{lote}}{{/fundo}}' => 'mal anidadas',
            '{{/lotes}}' => 'cierre de sección',
            'Total: {{lotes}}' => 'es una lista',
            '{{> otra_plantilla}}' => 'no está permitida',
            '{{=<% %>=}}<%placa%>' => 'no está permitida',
            '{{conductor.nombre}}' => 'sin nombres con punto',
            '{{lote}}' => 'lote',   // campo de lote fuera de la sección
            '   ' => 'vacía',
            str_repeat('x', 4097) => '4096',
        ];
        foreach ($casos as $plantilla => $pista) {
            $errores = $this->motor->validar('viaje.salida', $plantilla);
            $this->assertNotEmpty($errores, "Debía rechazarse: [{$plantilla}]");
            $this->assertStringContainsString($pista, implode(' ', $errores), "Mensaje poco claro para: {$plantilla}");
        }
    }

    public function test_acepta_secciones_de_lista_condicionales_y_comentarios(): void
    {
        $plantilla = "{{! comentario }}{{#lotes}}- {{lote}} {{variedad}} ({{placa}}){{/lotes}}{{^total_ganchos}}Sin ganchos{{/total_ganchos}}";

        $this->assertSame([], $this->motor->validar('viaje.salida', $plantilla));
        $this->assertSame(['Fragmento de lote: la variable «placa» no existe para este tipo de notificación.'],
            $this->motor->validar('viaje.salida', '{{placa}}', 'Lote {{lote}} {{placa}}'));
    }

    public function test_un_borrador_invalido_no_se_guarda(): void
    {
        $plantillaId = (int) DB::table('notif.plantillas')->where('tipo_codigo', 'viaje.salida')->value('id');
        $antes = DB::table('notif.plantilla_versiones')->where('plantilla_id', $plantillaId)->count();

        try {
            $this->plantillas->guardarBorrador($plantillaId, 'Hola {{nombre_inexistente}}');
            $this->fail('Debía rechazarse');
        } catch (PlantillaInvalida $e) {
            $this->assertNotEmpty($e->errores);
        }
        $this->assertSame($antes, DB::table('notif.plantilla_versiones')->where('plantilla_id', $plantillaId)->count());
    }

    public function test_publicar_y_restaurar_mantienen_una_sola_version_publicada(): void
    {
        $plantillaId = (int) DB::table('notif.plantillas')->where('tipo_codigo', 'viaje.salida')->value('id');
        $original = (int) DB::table('notif.plantillas')->where('id', $plantillaId)->value('version_publicada_id');

        $nueva = $this->plantillas->guardarBorrador($plantillaId, "🚛 {{placa}} → {{destino}}", null, 'Versión corta');
        $this->plantillas->publicar($nueva);

        $this->assertSame('🚛 F9J-813 → SAFCO', $this->plantillas->generar('viaje.salida', $this->datosEjemplo())['texto']);
        $this->assertSame(1, DB::table('notif.plantilla_versiones')->where('plantilla_id', $plantillaId)->where('estado', 'publicada')->count());
        $this->assertSame('archivada', DB::table('notif.plantilla_versiones')->where('id', $original)->value('estado'));

        $restaurada = $this->plantillas->restaurar($original);
        $this->plantillas->publicar($restaurada);

        $this->assertSame(self::ESPERADO, $this->plantillas->generar('viaje.salida', $this->datosEjemplo())['texto']);
        $this->assertTrue(DB::table('core.audit_log')->where('accion', 'plantilla.publicar')
            ->where('entidad_id', (string) $plantillaId)->exists(), 'publicar queda auditado');
    }
}
