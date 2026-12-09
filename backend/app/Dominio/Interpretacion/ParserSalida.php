<?php

namespace App\Dominio\Interpretacion;

use App\Dominio\Texto\Normalizador;

/**
 * Parser determinista del mensaje de salida en formato estándar (RN-1). Devuelve una Interpretacion (contrato C5)
 * con los textos tal como aparecen, o null si el mensaje no está en el formato estándar (entonces se usa la IA).
 * No consulta la BD: la resolución de catálogos y las validaciones de negocio las hace NormalizadorSalida.
 */
final class ParserSalida
{
    /** Etiqueta canónica => variantes aceptadas (además de hasta 1–2 errores de escritura, RN-1.5). */
    private const ETIQUETAS = [
        'fundo' => ['FUNDO'],
        'destino' => ['DESTINO'],
        'conductor' => ['CONDUCTOR', 'CHOFER'],
        'licencia' => ['LICENCIA', 'BREVETE'],
        'marca' => ['MARCA'],
        'placa' => ['PLACA'],
        'fecha' => ['FECHA'],
        'hora' => ['HORA'],
        'lote' => ['LOTE'],
        'variedad' => ['VARIEDAD'],
        'jabas' => ['JABAS', 'JABA'],
        'parihuelas' => ['PARIHUELAS', 'PARIHUELA'],
        'ganchos' => ['GANCHOS', 'GANCHO'],
        'cobertores' => ['COBERTORES', 'COBERTOR'],
    ];

    private const CAMPOS_SALIDA = ['fundo', 'destino', 'conductor', 'licencia', 'marca', 'placa', 'fecha', 'hora'];
    private const CAMPOS_LOTE = ['lote', 'variedad', 'jabas', 'parihuelas'];
    private const OBLIGATORIOS = ['fundo', 'destino', 'conductor', 'licencia', 'placa', 'fecha', 'hora'];

    /** Mínimo de etiquetas distintas para considerar que el mensaje está en el formato estándar. */
    private const MIN_ETIQUETAS = 4;

    private const SALUDOS = '/^(hola|buen[oa]s?( dias| tardes| noches)?|gracias|muchas gracias|ok|okey|listo|saludos|ya)[\s!.,]*$/iu';

    /**
     * @param  bool  $parcial  true para la respuesta a una pregunta: acepta pocas etiquetas y no detecta saludos
     */
    public function interpretar(string $texto, bool $parcial = false): ?array
    {
        if (! $parcial && preg_match(self::SALUDOS, trim(Normalizador::clave($texto)))) {
            return $this->vacia('irrelevante');
        }

        $salida = array_fill_keys(self::CAMPOS_SALIDA, null) + ['ganchos' => null, 'cobertores' => null, 'lotes' => []];
        $ambiguedades = [];
        $vistas = [];
        $loteActual = null;
        $enTotales = false;

        foreach (preg_split('/\R/u', $texto) as $linea) {
            [$etiqueta, $valor] = $this->separar($linea);
            if ($etiqueta === null) {
                // "TOTALES" / "TOTAL JABAS": desde aquí jabas y parihuelas son totales (se recalculan; se ignoran)
                if (preg_match('/^TOTAL/', Normalizador::clave($this->sinAdornos($linea)))) {
                    $enTotales = true;
                }

                continue;
            }
            $vistas[$etiqueta] = true;

            if (in_array($etiqueta, self::CAMPOS_SALIDA, true)) {
                if ($salida[$etiqueta] !== null && $valor !== null && $salida[$etiqueta] !== $valor) {
                    $ambiguedades[] = ['campo' => $etiqueta, 'detalle' => "Aparece dos veces: «{$salida[$etiqueta]}» y «{$valor}»"];
                }
                $salida[$etiqueta] ??= $valor;

                continue;
            }

            if ($etiqueta === 'ganchos' || $etiqueta === 'cobertores') {
                $salida[$etiqueta] = $this->entero($valor, $etiqueta, $ambiguedades) ?? $salida[$etiqueta];

                continue;
            }

            if ($enTotales) {
                continue;   // jabas / parihuelas de la sección de totales
            }

            if ($etiqueta === 'lote' || $loteActual === null) {
                $salida['lotes'][] = array_fill_keys(self::CAMPOS_LOTE, null);
                $loteActual = array_key_last($salida['lotes']);
            }
            $salida['lotes'][$loteActual][$etiqueta] = in_array($etiqueta, ['jabas', 'parihuelas'], true)
                ? $this->entero($valor, $etiqueta, $ambiguedades)
                : $valor;
        }

        if (! $parcial && count($vistas) < self::MIN_ETIQUETAS) {
            return null;   // no es el formato estándar
        }

        $faltantes = [];
        foreach (self::OBLIGATORIOS as $campo) {
            if ($salida[$campo] === null) {
                $faltantes[] = $campo;
            }
        }
        if ($salida['lotes'] === []) {
            $faltantes[] = 'lotes';
        }
        foreach ($salida['lotes'] as $i => $lote) {
            foreach (['lote', 'jabas', 'parihuelas'] as $campo) {
                if ($lote[$campo] === null) {
                    $faltantes[] = 'lotes.'.($i + 1).'.'.$campo;
                }
            }
        }

        return [
            'intencion' => 'registro_salida',
            'referencia_viaje' => null,
            'salida' => $salida,
            'operaciones' => [],
            'faltantes' => $faltantes,
            'ambiguedades' => $ambiguedades,
        ];
    }

    /**
     * Interpreta líneas "ETIQUETA valor" sueltas (respuesta a una pregunta): solo devuelve los campos reconocidos.
     *
     * @return array<string, string|null>
     */
    public function campos(string $texto): array
    {
        $campos = [];
        foreach (preg_split('/\R/u', $texto) as $linea) {
            [$etiqueta, $valor] = $this->separar($linea);
            if ($etiqueta !== null && in_array($etiqueta, self::CAMPOS_SALIDA, true) && $valor !== null) {
                $campos[$etiqueta] = $valor;
            }
        }

        return $campos;
    }

    /** @return array{0: ?string, 1: ?string} [etiqueta canónica, valor tal como aparece] */
    private function separar(string $linea): array
    {
        $linea = $this->sinAdornos($linea);
        if (! preg_match('/^([\p{L}]+)\s*[:=\-]?\s*(.*)$/u', $linea, $m)) {
            return [null, null];
        }
        $etiqueta = $this->etiqueta($m[1]);
        if ($etiqueta === null) {
            return [null, null];
        }
        $valor = trim($m[2], " \t:;-=");

        return [$etiqueta, $valor === '' ? null : $valor];
    }

    /** Quita emojis, viñetas y espacios al inicio de la línea. */
    private function sinAdornos(string $linea): string
    {
        return preg_replace('/^[^\p{L}\p{N}]+/u', '', trim($linea)) ?? '';
    }

    private function etiqueta(string $palabra): ?string
    {
        $p = Normalizador::clave($palabra);
        $mejor = null;
        $mejorDistancia = PHP_INT_MAX;
        foreach (self::ETIQUETAS as $canonica => $variantes) {
            foreach ($variantes as $v) {
                $d = levenshtein($p, $v);
                // 4 letras (HORA, LOTE): exacta (evita HOLA → HORA); 5–6: 1 error (FUDO); 7 o más: 2 errores
                $tolerancia = strlen($v) >= 7 ? 2 : (strlen($v) >= 5 ? 1 : 0);
                if ($d <= $tolerancia && $d < $mejorDistancia) {
                    [$mejor, $mejorDistancia] = [$canonica, $d];
                }
            }
        }

        return $mejor;
    }

    private function entero(?string $valor, string $campo, array &$ambiguedades): ?int
    {
        if ($valor === null) {
            return null;
        }
        $n = Normalizador::entero($valor);
        if ($n === null) {
            $ambiguedades[] = ['campo' => $campo, 'detalle' => "«{$valor}» no es un número entero"];
        }

        return $n;
    }

    private function vacia(string $intencion): array
    {
        return ['intencion' => $intencion, 'referencia_viaje' => null, 'salida' => null, 'operaciones' => [],
            'faltantes' => [], 'ambiguedades' => []];
    }
}
