<?php

namespace App\Dominio\Interpretacion;

/**
 * Valida una Interpretacion (contrato C5, schemas/camiones/ia_interpretacion.schema.json) y verifica la evidencia de
 * cada valor (RN-9.4): todo valor debe aparecer en el texto del mensaje; si no aparece, se anula y pasa a
 * «faltantes». Validación estructural escrita a mano y equivalente al schema (sin dependencias nuevas).
 */
final class ValidadorInterpretacion
{
    private const INTENCIONES = ['registro_salida', 'correccion_viaje', 'cancelar_viaje', 'respuesta', 'irrelevante', 'desconocida'];
    private const OPS = ['fijar_campo', 'fijar_campo_lote', 'ajustar_cantidad_lote', 'agregar_lote', 'eliminar_lote', 'cancelar_viaje'];
    private const CAMPOS_OP = ['placa', 'conductor', 'licencia', 'marca', 'fundo', 'destino', 'fecha_salida', 'hora_salida',
        'ganchos', 'cobertores', 'lote', 'variedad', 'jabas', 'parihuelas'];
    private const CAMPOS_SALIDA = ['fundo', 'destino', 'conductor', 'licencia', 'marca', 'placa', 'fecha', 'hora', 'ganchos', 'cobertores', 'lotes'];
    private const CAMPOS_LOTE = ['lote', 'variedad', 'jabas', 'parihuelas'];
    private const CAMPOS_OPERACION = ['op', 'campo', 'lote', 'valor_anterior', 'valor_nuevo', 'delta', 'lote_nuevo', 'motivo'];

    /**
     * Errores de estructura (vacío = válida).
     *
     * @return list<string>
     */
    public function estructura(mixed $i): array
    {
        $e = [];
        if (! $this->objeto($i, ['intencion', 'referencia_viaje', 'salida', 'operaciones', 'faltantes', 'ambiguedades'], '$', $e)) {
            return $e;
        }
        if (! in_array($i['intencion'], self::INTENCIONES, true)) {
            $e[] = '$.intencion: valor no permitido';
        }
        if ($i['referencia_viaje'] !== null && $this->objeto($i['referencia_viaje'], ['tipo', 'valor'], '$.referencia_viaje', $e)) {
            if (! in_array($i['referencia_viaje']['tipo'], ['codigo', 'placa', 'contexto'], true)) {
                $e[] = '$.referencia_viaje.tipo: valor no permitido';
            }
            $this->textoONull($i['referencia_viaje']['valor'], '$.referencia_viaje.valor', $e);
        }
        if ($i['salida'] !== null && $this->objeto($i['salida'], self::CAMPOS_SALIDA, '$.salida', $e)) {
            foreach (['fundo', 'destino', 'conductor', 'licencia', 'marca', 'placa', 'fecha', 'hora'] as $c) {
                $this->textoONull($i['salida'][$c], "\$.salida.{$c}", $e);
            }
            $this->enteroONull($i['salida']['ganchos'], '$.salida.ganchos', $e);
            $this->enteroONull($i['salida']['cobertores'], '$.salida.cobertores', $e);
            if (! is_array($i['salida']['lotes']) || ! array_is_list($i['salida']['lotes'])) {
                $e[] = '$.salida.lotes: debe ser una lista';
            } else {
                foreach ($i['salida']['lotes'] as $n => $lote) {
                    $this->lote($lote, "\$.salida.lotes[{$n}]", $e);
                }
            }
        }
        if (! is_array($i['operaciones']) || ! array_is_list($i['operaciones'])) {
            $e[] = '$.operaciones: debe ser una lista';
        } else {
            foreach ($i['operaciones'] as $n => $op) {
                $r = "\$.operaciones[{$n}]";
                if (! $this->objeto($op, self::CAMPOS_OPERACION, $r, $e)) {
                    continue;
                }
                if (! in_array($op['op'], self::OPS, true)) {
                    $e[] = "{$r}.op: valor no permitido";
                }
                if ($op['campo'] !== null && ! in_array($op['campo'], self::CAMPOS_OP, true)) {
                    $e[] = "{$r}.campo: valor no permitido";
                }
                foreach (['lote', 'valor_anterior', 'valor_nuevo', 'motivo'] as $c) {
                    $this->textoONull($op[$c], "{$r}.{$c}", $e);
                }
                if ($op['delta'] !== null && ! is_int($op['delta'])) {
                    $e[] = "{$r}.delta: debe ser entero o null";
                }
                if ($op['lote_nuevo'] !== null) {
                    $this->lote($op['lote_nuevo'], "{$r}.lote_nuevo", $e);
                }
            }
        }
        foreach (['faltantes'] as $c) {
            if (! is_array($i[$c]) || ! array_is_list($i[$c]) || array_filter($i[$c], fn ($x) => ! is_string($x)) !== []) {
                $e[] = "\$.{$c}: debe ser una lista de textos";
            }
        }
        if (! is_array($i['ambiguedades']) || ! array_is_list($i['ambiguedades'])) {
            $e[] = '$.ambiguedades: debe ser una lista';
        } else {
            foreach ($i['ambiguedades'] as $n => $a) {
                if ($this->objeto($a, ['campo', 'detalle'], "\$.ambiguedades[{$n}]", $e)) {
                    $this->texto($a['campo'], "\$.ambiguedades[{$n}].campo", $e);
                    $this->texto($a['detalle'], "\$.ambiguedades[{$n}].detalle", $e);
                }
            }
        }

        return $e;
    }

    /**
     * Anula los valores de la salida y de las operaciones que no aparecen en $texto y los agrega a «faltantes».
     *
     * @return array{0: array, 1: list<string>} [interpretación depurada, campos anulados]
     */
    public function exigirEvidencia(array $i, string $texto): array
    {
        $ev = new Evidencia($texto);
        $anulados = [];

        if (is_array($i['salida'])) {
            foreach (['fundo', 'destino', 'conductor', 'licencia', 'marca'] as $c) {
                if ($i['salida'][$c] !== null && ! $ev->texto($i['salida'][$c])) {
                    $i['salida'][$c] = null;
                    $anulados[] = $c;
                }
            }
            $checks = ['placa' => fn ($v) => $ev->placa($v), 'fecha' => fn ($v) => $ev->fecha($v), 'hora' => fn ($v) => $ev->hora($v)];
            foreach ($checks as $c => $ok) {
                if ($i['salida'][$c] !== null && ! $ok($i['salida'][$c])) {
                    $i['salida'][$c] = null;
                    $anulados[] = $c;
                }
            }
            foreach (['ganchos', 'cobertores'] as $c) {
                if ($i['salida'][$c] !== null && ! $ev->numero($i['salida'][$c])) {
                    $i['salida'][$c] = null;
                    $anulados[] = $c;
                }
            }
            foreach ($i['salida']['lotes'] as $n => $lote) {
                foreach (self::CAMPOS_LOTE as $c) {
                    $v = $lote[$c];
                    $ok = $v === null || (is_int($v) ? $ev->numero($v) : $ev->texto($v));
                    if (! $ok) {
                        $i['salida']['lotes'][$n][$c] = null;
                        $anulados[] = 'lotes.'.($n + 1).'.'.$c;
                    }
                }
            }
        }

        foreach ($i['operaciones'] as $n => $op) {
            foreach (['valor_nuevo', 'valor_anterior', 'lote'] as $c) {
                if ($op[$c] !== null && ! $ev->texto($op[$c]) && ! $ev->placa($op[$c]) && ! $ev->hora($op[$c])) {
                    $i['operaciones'][$n][$c] = null;
                    $anulados[] = "operaciones.{$n}.{$c}";
                }
            }
            if ($op['motivo'] !== null && ! $ev->texto($op['motivo'])) {   // M4 (QA 3.6)
                $i['operaciones'][$n]['motivo'] = null;
                $anulados[] = "operaciones.{$n}.motivo";
            }
            if ($op['delta'] !== null && ! $ev->numero(abs($op['delta']))) {
                $i['operaciones'][$n]['delta'] = null;
                $anulados[] = "operaciones.{$n}.delta";
            }
            if (is_array($op['lote_nuevo'])) {   // 3.6: el lote nuevo también necesita evidencia
                foreach (self::CAMPOS_LOTE as $c) {
                    $v = $op['lote_nuevo'][$c];
                    if ($v !== null && ! (is_int($v) ? $ev->numero($v) : $ev->texto($v))) {
                        $i['operaciones'][$n]['lote_nuevo'][$c] = null;
                        $anulados[] = "operaciones.{$n}.lote_nuevo.{$c}";
                    }
                }
            }
        }

        // 3.6: la placa o el código con que se identifica el viaje debe estar en el texto; si no, se usa el contexto
        $ref = $i['referencia_viaje'];
        if (is_array($ref) && $ref['valor'] !== null && ! $ev->placa($ref['valor']) && ! $ev->texto($ref['valor'])) {
            $i['referencia_viaje']['valor'] = null;
            $anulados[] = 'referencia_viaje.valor';
        }

        $i['faltantes'] = array_values(array_unique(array_merge($i['faltantes'], $anulados)));

        return [$i, $anulados];
    }

    private function objeto(mixed $v, array $claves, string $ruta, array &$e): bool
    {
        if (! is_array($v) || ($v !== [] && array_is_list($v))) {
            $e[] = "{$ruta}: debe ser un objeto";

            return false;
        }
        $faltan = array_diff($claves, array_keys($v));
        $sobran = array_diff(array_keys($v), $claves);
        if ($faltan !== []) {
            $e[] = "{$ruta}: faltan ".implode(', ', $faltan);
        }
        if ($sobran !== []) {
            $e[] = "{$ruta}: claves no permitidas ".implode(', ', $sobran);
        }

        return $faltan === [] && $sobran === [];
    }

    private function lote(mixed $lote, string $ruta, array &$e): void
    {
        if ($this->objeto($lote, self::CAMPOS_LOTE, $ruta, $e)) {
            $this->textoONull($lote['lote'], "{$ruta}.lote", $e);
            $this->textoONull($lote['variedad'], "{$ruta}.variedad", $e);
            $this->enteroONull($lote['jabas'], "{$ruta}.jabas", $e);
            $this->enteroONull($lote['parihuelas'], "{$ruta}.parihuelas", $e);
        }
    }

    private function texto(mixed $v, string $ruta, array &$e): void
    {
        if (! is_string($v) || mb_strlen($v) > 500) {
            $e[] = "{$ruta}: debe ser texto (máx. 500)";
        }
    }

    private function textoONull(mixed $v, string $ruta, array &$e): void
    {
        if ($v !== null) {
            $this->texto($v, $ruta, $e);
        }
    }

    private function enteroONull(mixed $v, string $ruta, array &$e): void
    {
        if ($v !== null && (! is_int($v) || $v < 0)) {
            $e[] = "{$ruta}: debe ser un entero ≥ 0 o null";
        }
    }
}
