<?php

namespace App\Dominio\Interpretacion;

use App\Dominio\Operaciones\ResolutorViaje;
use App\Dominio\Texto\Normalizador;

/**
 * Parser determinista de operaciones (sin IA, RN-9.1) y de respuestas simples (RN-4.3):
 *  - CANCELAR <placa|código> <motivo>
 *  - CORREGIR <placa|código> <CAMPO> <valor>        (PLACA, CONDUCTOR, LICENCIA, MARCA, FUNDO, DESTINO, FECHA, HORA,
 *                                                     GANCHOS, COBERTORES)
 *  - CORREGIR <placa|código> LOTE <código> <CAMPO> <valor>   (VARIEDAD, JABAS, PARIHUELAS, LOTE)
 * Devuelve una Interpretacion (schema v2) o null si el texto no tiene ese formato.
 */
final class ParserOperaciones
{
    private const CAMPOS_VIAJE = ['PLACA' => 'placa', 'CONDUCTOR' => 'conductor', 'CHOFER' => 'conductor',
        'LICENCIA' => 'licencia', 'MARCA' => 'marca', 'FUNDO' => 'fundo', 'DESTINO' => 'destino',
        'FECHA' => 'fecha_salida', 'HORA' => 'hora_salida', 'GANCHOS' => 'ganchos', 'COBERTORES' => 'cobertores'];

    private const CAMPOS_LOTE = ['VARIEDAD' => 'variedad', 'JABAS' => 'jabas', 'PARIHUELAS' => 'parihuelas',
        'LOTE' => 'lote', 'CODIGO' => 'lote'];

    public function interpretar(string $texto): ?array
    {
        $t = trim(preg_replace('/\s+/u', ' ', $texto) ?? '');

        if (preg_match('/^CANCELA(?:R)?\s+(?:EL\s+VIAJE\s+)?(\S+)\s+(.{3,})$/iu', $t, $m)) {
            $ref = $this->referencia($m[1]);
            if ($ref === null) {
                return null;
            }

            return $this->interpretacion('cancelar_viaje', $ref, [$this->op('cancelar_viaje', motivo: trim($m[2], " :-,"))]);
        }

        if (! preg_match('/^CORREGIR\s+(\S+)\s+(.+)$/iu', $t, $m) || ($ref = $this->referencia($m[1])) === null) {
            return null;
        }
        $resto = $m[2];
        if (preg_match('/^LOTE:?\s+(\S+)\s+(\S+):?\s+(.+)$/iu', $resto, $l)
            && ($campo = self::CAMPOS_LOTE[Normalizador::clave($l[2])] ?? null) !== null) {
            return $this->interpretacion('correccion_viaje', $ref,
                [$this->op('fijar_campo_lote', campo: $campo, lote: $l[1], valor: trim($l[3]))]);
        }
        if (preg_match('/^(\S+?):?\s+(.+)$/u', $resto, $c) && ($campo = self::CAMPOS_VIAJE[Normalizador::clave($c[1])] ?? null) !== null) {
            return $this->interpretacion('correccion_viaje', $ref, [$this->op('fijar_campo', campo: $campo, valor: trim($c[2]))]);
        }

        return null;
    }

    /** «sí», «si», «ok», «confirmo»… (RN-4.3) */
    public static function esSi(string $texto): bool
    {
        return (bool) preg_match('/^(SI|OK|OKEY|OKAY|CONFIRMO|CONFIRMADO|DALE|CORRECTO|DE ACUERDO|APLICA|APLICAR)[\s!.]*$/u',
            Normalizador::clave($texto));
    }

    /** «no», «cancelar», «descartar»… */
    public static function esNo(string $texto): bool
    {
        return (bool) preg_match('/^(NO|CANCELA|CANCELAR|DESCARTA|DESCARTAR|NO APLICAR)[\s!.]*$/u', Normalizador::clave($texto));
    }

    /** Número de opción («2», «opción 2»). */
    public static function opcion(string $texto): ?int
    {
        return preg_match('/^(?:OPCION\s*)?(\d{1,2})[\s.)]*$/u', Normalizador::clave($texto), $m) ? (int) $m[1] : null;
    }

    private function referencia(string $valor): ?array
    {
        if (ResolutorViaje::esCodigo($valor)) {
            return ['tipo' => 'codigo', 'valor' => Normalizador::clave($valor)];
        }

        return Normalizador::placaValida($valor) ? ['tipo' => 'placa', 'valor' => $valor] : null;
    }

    private function op(string $op, ?string $campo = null, ?string $lote = null, ?string $valor = null, ?string $motivo = null): array
    {
        return ['op' => $op, 'campo' => $campo, 'lote' => $lote, 'valor_anterior' => null, 'valor_nuevo' => $valor,
            'delta' => null, 'lote_nuevo' => null, 'motivo' => $motivo];
    }

    private function interpretacion(string $intencion, array $ref, array $ops): array
    {
        return ['intencion' => $intencion, 'referencia_viaje' => $ref, 'salida' => null, 'operaciones' => $ops,
            'faltantes' => [], 'ambiguedades' => []];
    }
}
