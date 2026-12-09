<?php

namespace App\Dominio\Viajes;

use App\Dominio\Texto\Normalizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Convierte la «salida» de una Interpretacion (textos tal como aparecen) en un RegistroViaje normalizado (contrato C6)
 * con los IDs de catálogo resueltos. Nunca completa datos por suposición (RF-SAL-06): lo que falta o no se reconoce
 * se devuelve en «faltantes», con el motivo, para preguntarlo.
 */
final class NormalizadorSalida
{
    public const ETIQUETAS = [
        'fundo' => 'fundo', 'destino' => 'destino', 'conductor' => 'nombre del conductor',
        'licencia' => 'licencia del conductor', 'placa' => 'placa', 'fecha' => 'fecha de salida',
        'hora' => 'hora de salida', 'lotes' => 'detalle de lotes',
        'lote' => 'código de lote', 'variedad' => 'variedad', 'jabas' => 'jabas', 'parihuelas' => 'parihuelas',
    ];

    private const MAX_FUTURO_MIN = 15;     // RN-2.2
    private const MAX_PASADO_H = 48;
    private const ADVERTENCIA_PASADO_H = 12;

    /**
     * @return array{registro: ?array, faltantes: list<array{campo:string, motivo:?string}>, advertencias: list<string>}
     */
    public function normalizar(array $salida, string $interpretadoPor): array
    {
        $faltantes = [];
        $advertencias = [];
        $falta = function (string $campo, ?string $motivo = null) use (&$faltantes) {
            $faltantes[] = ['campo' => $campo, 'motivo' => $motivo];
        };

        $fundo = $this->catalogo('transporte.fundos', $salida['fundo'] ?? null, 'fundo', $falta);
        $destino = $this->catalogo('transporte.destinos', $salida['destino'] ?? null, 'destino', $falta);

        $conductor = trim((string) ($salida['conductor'] ?? ''));
        if (mb_strlen($conductor) < 3) {
            $falta('conductor');
        }
        $licencia = Normalizador::licencia((string) ($salida['licencia'] ?? ''));
        if (strlen($licencia) < 5) {
            $falta('licencia', $salida['licencia'] ?? null ? "«{$salida['licencia']}» no parece una licencia" : null);
        }
        $placa = null;
        if (($salida['placa'] ?? null) === null) {
            $falta('placa');
        } elseif (! Normalizador::placaValida($salida['placa'])) {
            $falta('placa', "«{$salida['placa']}» no es una placa válida");
        } else {
            $placa = Normalizador::placa($salida['placa']);
        }

        $fechaSalida = $this->fechaHora($salida['fecha'] ?? null, $salida['hora'] ?? null, $falta, $advertencias);

        $lotes = [];
        $variedadAnterior = null;
        $listaLotes = $salida['lotes'] ?? [];
        if ($listaLotes === []) {
            $falta('lotes');
        }
        foreach ($listaLotes as $n => $l) {
            $orden = $n + 1;
            $codigo = Normalizador::clave((string) ($l['lote'] ?? ''));
            if ($codigo === '') {
                $falta("lotes.{$orden}.lote");
            }
            // RN-1.2: sin variedad hereda la del lote anterior; el primero se pregunta
            $variedadTexto = $l['variedad'] ?? $variedadAnterior;
            $variedad = null;
            if ($variedadTexto === null) {
                $falta("lotes.{$orden}.variedad");
            } else {
                $variedad = $this->buscar('transporte.variedades', $variedadTexto, true);
                if ($variedad === null) {
                    $falta("lotes.{$orden}.variedad", "No reconozco la variedad «{$variedadTexto}»");
                }
                $variedadAnterior = $variedadTexto;
            }
            foreach (['jabas', 'parihuelas'] as $c) {
                if (! is_int($l[$c] ?? null) || $l[$c] < 0) {
                    $falta("lotes.{$orden}.{$c}");
                }
            }
            $lotes[] = ['orden' => $orden, 'lote' => $codigo, 'variedad_id' => $variedad?->id,
                'variedad' => $variedad?->nombre, 'jabas' => $l['jabas'] ?? null, 'parihuelas' => $l['parihuelas'] ?? null];
        }

        if ($faltantes !== []) {
            return ['registro' => null, 'faltantes' => $faltantes, 'advertencias' => $advertencias];
        }

        return [
            'registro' => [
                'fundo_id' => $fundo->id, 'fundo' => $fundo->codigo,
                'destino_id' => $destino->id, 'destino' => $destino->codigo,
                'conductor' => preg_replace('/\s+/u', ' ', $conductor), 'licencia' => $licencia,
                'marca' => ($m = trim((string) ($salida['marca'] ?? ''))) === '' ? null : mb_strtoupper($m),
                'placa' => $placa, 'placa_display' => Normalizador::placaDisplay($placa),
                'fecha_salida' => $fechaSalida,
                'ganchos' => (int) ($salida['ganchos'] ?? 0), 'cobertores' => (int) ($salida['cobertores'] ?? 0),
                'lotes' => $lotes,
                'interpretado_por' => $interpretadoPor,
            ],
            'faltantes' => [],
            'advertencias' => $advertencias,
        ];
    }

    /** Texto para preguntar lo que falta (sin IA), con un ejemplo de respuesta por cada dato. */
    public static function pregunta(array $faltantes): string
    {
        $lineas = [];
        $ejemplos = [];
        foreach ($faltantes as $f) {
            $partes = explode('.', $f['campo']);
            $nombre = self::ETIQUETAS[end($partes)] ?? $f['campo'];
            if (count($partes) === 3) {
                $nombre .= " del lote {$partes[1]}";
            }
            $lineas[] = '• '.($f['motivo'] ? "{$f['motivo']}: envía {$nombre}" : ucfirst($nombre));
            $ejemplos[] = mb_strtoupper(end($partes) === 'lotes' ? 'LOTE' : end($partes)).' …';
        }

        return "Para registrar la salida necesito:\n".implode("\n", $lineas)
            ."\nRespóndeme con una línea por dato, por ejemplo:\n".implode("\n", array_unique($ejemplos));
    }

    private function catalogo(string $tabla, ?string $texto, string $campo, callable $falta): ?object
    {
        if ($texto === null || trim($texto) === '') {
            $falta($campo);

            return null;
        }
        $fila = $this->buscar($tabla, $texto);
        if ($fila === null) {
            $falta($campo, "No reconozco el {$campo} «{$texto}»");
        }

        return $fila;
    }

    /** Por código, nombre (opcional) o alias, sin distinguir mayúsculas ni tildes; solo activos (RN-1.6). */
    private function buscar(string $tabla, string $texto, bool $porNombre = false): ?object
    {
        $clave = Normalizador::clave($texto);
        $filas = DB::table($tabla)->where('activo', true)->get();
        foreach ($filas as $f) {
            $candidatos = array_merge([$f->codigo], $porNombre ? [$f->nombre] : [], $this->arreglo($f->alias));
            foreach ($candidatos as $c) {
                if (Normalizador::clave($c) === $clave) {
                    return $f;
                }
            }
        }

        return null;
    }

    private function arreglo(?string $pg): array
    {
        if ($pg === null || $pg === '{}') {
            return [];
        }

        return str_getcsv(trim($pg, '{}'), ',', '"', '\\');
    }

    private function fechaHora(?string $fecha, ?string $hora, callable $falta, array &$advertencias): ?string
    {
        $f = $fecha === null ? null : Normalizador::fecha($fecha);
        $h = $hora === null ? null : Normalizador::hora($hora);
        if ($fecha === null || $f === null) {
            $falta('fecha', $fecha === null ? null : "«{$fecha}» no es una fecha válida (dd/mm/aaaa)");
        }
        if ($hora === null || $h === null) {
            $falta('hora', $hora === null ? null : "«{$hora}» no es una hora válida (HH:MM)");
        }
        if ($f === null || $h === null) {
            return null;
        }

        $salida = CarbonImmutable::parse("{$f} {$h}", 'America/Lima');
        $ahora = CarbonImmutable::now('America/Lima');
        if ($salida->greaterThan($ahora->addMinutes(self::MAX_FUTURO_MIN))) {
            $falta('fecha', 'La fecha y hora de salida están en el futuro');
            $falta('hora');

            return null;
        }
        if ($salida->lessThan($ahora->subHours(self::MAX_PASADO_H))) {
            $falta('fecha', 'La salida tiene más de '.self::MAX_PASADO_H.' h; solo se registra desde el panel');
            $falta('hora');

            return null;
        }
        if ($salida->lessThan($ahora->subHours(self::ADVERTENCIA_PASADO_H))) {
            $advertencias[] = 'La salida tiene más de '.self::ADVERTENCIA_PASADO_H.' h';
        }

        return $salida->format('Y-m-d\TH:i:sP');
    }
}
