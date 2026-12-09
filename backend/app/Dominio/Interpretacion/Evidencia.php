<?php

namespace App\Dominio\Interpretacion;

use App\Dominio\Texto\Normalizador;

/** ¿Aparece este valor en el texto del mensaje? (RN-9.4: la IA no inventa datos). */
final class Evidencia
{
    private string $plano;      // mayúsculas sin tildes, solo letras/números separados por un espacio
    private string $compacto;   // sin separadores (placas: "F9J 813" = "F9J-813" = "F9J813")
    /** @var list<int> */
    private array $numeros;
    /** @var list<string> */
    private array $horas = [];
    /** @var list<string> */
    private array $fechas = [];

    public function __construct(string $texto)
    {
        $this->plano = ' '.Normalizador::clave(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $texto) ?? '').' ';
        $this->compacto = str_replace(' ', '', $this->plano);
        // las cantidades solo se evidencian con números sueltos: no valen las partes de fechas, horas ni códigos
        // alfanuméricos (el «28» de 28/11/2026, el «5» de H5, el «9» de F9J)
        $sinFechasNiHoras = preg_replace(['/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}\b/', '/\b\d{1,2}\s*[:.]\s*\d{2}\b/'], ' ', $texto) ?? '';
        preg_match_all('/(?<![\p{L}\p{N}])\d+(?![\p{L}\p{N}])/u', $sinFechasNiHoras, $m);
        $this->numeros = array_map('intval', $m[0]);
        preg_match_all('/\b\d{1,2}\s*[:.]\s*\d{2}(?:\s*(?:am|pm|a\.m\.|p\.m\.|h))?/iu', $texto, $m);
        foreach ($m[0] as $h) {
            if (($n = Normalizador::hora($h)) !== null) {
                $this->horas[] = $n;
            }
        }
        preg_match_all('/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}\b/', $texto, $m);
        foreach ($m[0] as $f) {
            if (($n = Normalizador::fecha($f)) !== null) {
                $this->fechas[] = $n;
            }
        }
    }

    /** Cada palabra del valor aparece como palabra en el texto. */
    public function texto(string $valor): bool
    {
        $palabras = array_filter(explode(' ', Normalizador::clave(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $valor) ?? '')));
        if ($palabras === []) {
            return false;
        }
        foreach ($palabras as $p) {
            if (! str_contains($this->plano, " {$p} ")) {
                return false;
            }
        }

        return true;
    }

    public function placa(string $valor): bool
    {
        $p = Normalizador::placa($valor);

        return $p !== '' && str_contains($this->compacto, $p);
    }

    public function numero(int $valor): bool
    {
        return in_array($valor, $this->numeros, true);
    }

    public function hora(string $valor): bool
    {
        $h = Normalizador::hora($valor);

        return $h !== null && in_array($h, $this->horas, true);
    }

    public function fecha(string $valor): bool
    {
        $f = Normalizador::fecha($valor);

        return $f !== null && in_array($f, $this->fechas, true);
    }
}
