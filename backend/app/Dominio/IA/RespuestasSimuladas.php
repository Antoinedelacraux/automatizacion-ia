<?php

namespace App\Dominio\IA;

use App\Dominio\Texto\Normalizador;

/**
 * Respuestas simuladas de la IA para AI_MODE=mock (costo cero). Viven en prompts/<flujo>/mock/ (junto a vN.md): `mapa.json` asocia
 * cada fixture al texto exacto del mensaje (comparado normalizado) y el resto de mensajes recibe «desconocida».
 * Un fixture puede tener una variante para el reintento (`<nombre>.reintento.json`).
 */
final class RespuestasSimuladas
{
    /** @return array{0:string, 1:string} [nombre del fixture, contenido JSON] */
    public static function para(string $texto, int $intento = 1): array
    {
        $dir = ServicioIA::ruta('prompts/'.dirname(ServicioIA::PROMPT).'/mock');
        $mapa = json_decode((string) @file_get_contents("{$dir}/mapa.json"), true) ?: [];
        $hash = Normalizador::hashTexto($texto);

        $nombre = 'desconocida';
        foreach ($mapa as $fixture => $mensaje) {
            if (Normalizador::hashTexto((string) $mensaje) === $hash) {
                $nombre = $fixture;
                break;
            }
        }
        if ($intento > 1 && is_file("{$dir}/{$nombre}.reintento.json")) {
            $nombre .= '.reintento';
        }
        $contenido = @file_get_contents("{$dir}/{$nombre}.json");
        if ($contenido === false || ! preg_match('/^[a-z0-9_.]+$/', $nombre)) {
            throw new \RuntimeException("Falta la respuesta simulada {$nombre}");
        }

        return [$nombre, trim($contenido)];
    }
}
