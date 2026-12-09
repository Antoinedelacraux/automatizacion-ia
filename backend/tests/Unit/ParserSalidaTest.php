<?php

namespace Tests\Unit;

use App\Dominio\Interpretacion\Evidencia;
use App\Dominio\Interpretacion\ParserSalida;
use App\Dominio\Interpretacion\ValidadorInterpretacion;
use App\Dominio\Texto\Normalizador;
use PHPUnit\Framework\TestCase;

/** Parser determinista, normalizadores y verificación de evidencia (sin BD). */
class ParserSalidaTest extends TestCase
{
    public function test_formato_estandar_con_adornos_y_seccion_de_totales(): void
    {
        $texto = "🚛 SALIDA DE CAMIÓN\n📅 Fecha: 28/11/2026\n🕒 Hora: 08:59\n🏡 Fundo: PROCOM\n📍 Destino: SAFCO\n"
            ."🚘 Placa: F9J-813\nMarca: JAC\n👤 Conductor: Jaime Lionel Ruiz Qqueso\nLicencia: F43099008\n"
            ."🍇 Detalle de carga\nLote: H5\nVariedad: AUTUMN CRISP\nJabas: 400\nParihuelas: 8\nLote: H8\nJabas: 100\n"
            ."Parihuelas: 2\n📊 TOTALES\nJabas: 500\nParihuelas: 10\nGanchos: 0\nCobertores: 10";

        $i = (new ParserSalida)->interpretar($texto);

        $this->assertSame('registro_salida', $i['intencion']);
        $this->assertSame('PROCOM', $i['salida']['fundo']);
        $this->assertCount(2, $i['salida']['lotes'], 'los totales no abren lotes ni suman');
        $this->assertSame(['lote' => 'H8', 'variedad' => null, 'jabas' => 100, 'parihuelas' => 2], $i['salida']['lotes'][1]);
        $this->assertSame([0, 10], [$i['salida']['ganchos'], $i['salida']['cobertores']]);
        $this->assertSame([], $i['faltantes']);
        $this->assertSame([], (new ValidadorInterpretacion)->estructura($i), 'cumple el contrato C5');
    }

    public function test_texto_libre_y_saludos(): void
    {
        $p = new ParserSalida;
        $this->assertNull($p->interpretar('salió la F9J-813 a SAFCO con 400 jabas'));
        $this->assertSame('irrelevante', $p->interpretar('Buenos días!')['intencion']);
        // HOLA no se confunde con HORA
        $this->assertNull($p->interpretar("Hola\nte paso los datos luego"));
    }

    public function test_numeros_con_texto_quedan_ambiguos(): void
    {
        $i = (new ParserSalida)->interpretar("FUNDO PROCOM\nDESTINO SAFCO\nPLACA F9J813\nLOTE H5\nJABAS 400 aprox\nPARIHUELAS 8");

        $this->assertNull($i['salida']['lotes'][0]['jabas']);
        $this->assertContains('lotes.1.jabas', $i['faltantes']);
        $this->assertSame('jabas', $i['ambiguedades'][0]['campo']);
    }

    public function test_normalizadores(): void
    {
        $this->assertSame('F9J813', Normalizador::placa('f9j 813'));
        $this->assertSame('F9J-813', Normalizador::placaDisplay('F9J813'));
        $this->assertSame('08:59', Normalizador::hora('8.59'));
        $this->assertSame('20:15', Normalizador::hora('8:15 pm'));
        $this->assertNull(Normalizador::hora('25:00'));
        $this->assertSame('2026-11-28', Normalizador::fecha('28/11/26'));
        $this->assertNull(Normalizador::fecha('31/02/2026'));
        $this->assertSame(1200, Normalizador::entero('1 200'));
        $this->assertNull(Normalizador::entero('400 aprox'));
    }

    public function test_evidencia(): void
    {
        $e = new Evidencia('Salió la F9J 813 a las 8.59 del 28/11/2026, chofer Jaime Ruiz, 400 jabas');

        $this->assertTrue($e->placa('F9J-813'));
        $this->assertTrue($e->hora('08:59'));
        $this->assertTrue($e->fecha('28/11/26'));
        $this->assertTrue($e->texto('jaime ruiz'));
        $this->assertTrue($e->numero(400));
        $this->assertFalse($e->texto('VOLVO'));
        $this->assertFalse($e->numero(10));
        $this->assertFalse($e->hora('09:15'));
        // partes de fechas, horas y códigos no sirven como cantidades
        $this->assertFalse($e->numero(28));
        $this->assertFalse($e->numero(59));
        $this->assertFalse((new Evidencia('lote H5 400 jabas'))->numero(5));
    }

    public function test_estructura_invalida(): void
    {
        $v = new ValidadorInterpretacion;
        $this->assertNotEmpty($v->estructura(['intencion' => 'registro_salida']));
        $this->assertNotEmpty($v->estructura(['intencion' => 'borrar_todo', 'referencia_viaje' => null, 'salida' => null,
            'operaciones' => [], 'faltantes' => [], 'ambiguedades' => [], 'extra' => 1]));
    }
}
