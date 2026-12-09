<?php

namespace App\Dominio\Texto;

/** Normalizaciones puras (sin BD) compartidas por el parser, el registro y la verificación de evidencia. */
final class Normalizador
{
    /** Mayúsculas, sin tildes, espacios simples. */
    public static function clave(string $texto): string
    {
        $t = mb_strtoupper(trim($texto));
        $t = strtr($t, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);

        return preg_replace('/\s+/u', ' ', $t) ?? $t;
    }

    /** Placa normalizada: mayúsculas sin guiones ni espacios (RN-1.7). */
    public static function placa(string $placa): string
    {
        return preg_replace('/[^A-Z0-9]/', '', self::clave($placa)) ?? '';
    }

    /** Placa para mostrar: ABC-123 (3 + resto) cuando tiene 6 caracteres; si no, tal cual normalizada. */
    public static function placaDisplay(string $placa): string
    {
        $p = self::placa($placa);

        return strlen($p) === 6 ? substr($p, 0, 3).'-'.substr($p, 3) : $p;
    }

    public static function placaValida(string $placa): bool
    {
        $p = self::placa($placa);

        return (bool) preg_match('/^(?=.*\d)[A-Z0-9]{5,8}$/', $p);
    }

    /** Licencia normalizada: mayúsculas, sin espacios ni guiones. */
    public static function licencia(string $licencia): string
    {
        return preg_replace('/[^A-Z0-9]/', '', self::clave($licencia)) ?? '';
    }

    /** Nombre propio: espacios simples y mayúscula inicial en cada palabra. */
    public static function nombre(string $nombre): string
    {
        $n = preg_replace('/\s+/u', ' ', trim($nombre)) ?? '';

        return mb_convert_case(mb_strtolower($n), MB_CASE_TITLE);
    }

    /** Texto normalizado para deduplicar el mismo mensaje (RN-0.1). */
    public static function hashTexto(string $texto): string
    {
        return hash('sha256', self::clave(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $texto) ?? $texto));
    }

    /**
     * Hora en 24 h: 8:59, 08.59, 0859 h, 8:59 am → "08:59". null si no es válida.
     */
    public static function hora(string $texto): ?string
    {
        $t = self::clave($texto);
        if (! preg_match('/^(\d{1,2})\s*[:.H]?\s*(\d{2})\s*(H|HS|HRS|AM|PM|A\.M\.|P\.M\.)?$/', $t, $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        $sufijo = str_replace('.', '', $m[3] ?? '');
        if ($sufijo === 'PM' && $h < 12) {
            $h += 12;
        } elseif ($sufijo === 'AM' && $h === 12) {
            $h = 0;
        }

        return $h <= 23 && $min <= 59 ? sprintf('%02d:%02d', $h, $min) : null;
    }

    /** Fecha dd/mm/aa o dd/mm/aaaa (también con - o .) → "Y-m-d". null si no es válida. */
    public static function fecha(string $texto): ?string
    {
        if (! preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2}|\d{4})$/', trim($texto), $m)) {
            return null;
        }
        $anio = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];

        return checkdate((int) $m[2], (int) $m[1], $anio) ? sprintf('%04d-%02d-%02d', $anio, $m[2], $m[1]) : null;
    }

    /** Entero sin texto adicional (RN-1.5): "400", "1 200", "1.200" → 400 / 1200. */
    public static function entero(string $texto): ?int
    {
        $t = trim($texto);
        if (! preg_match('/^\d{1,3}([ .,]\d{3})*$|^\d+$/', $t)) {
            return null;
        }

        return (int) preg_replace('/\D/', '', $t);
    }
}
