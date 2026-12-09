<?php

namespace App\Dominio\Auditoria;

use Illuminate\Support\Facades\DB;

/**
 * Registro de auditoría (core.audit_log, solo inserción). Toda modificación de configuración, personas, permisos,
 * plantillas o viajes desde el panel pasa por aquí (CA-K08).
 */
class Auditor
{
    public const CANALES = ['whatsapp', 'panel', 'sistema'];

    public function registrar(
        string $accion,
        string $entidad,
        string $entidadId,
        mixed $antes,
        mixed $despues,
        ?int $actorId = null,
        string $canal = 'sistema',
        ?string $ip = null,
    ): int {
        if (! in_array($canal, self::CANALES, true)) {
            throw new \InvalidArgumentException("Canal de auditoría desconocido: {$canal}");
        }

        return (int) DB::table('core.audit_log')->insertGetId([
            'actor_id' => $actorId,
            'canal' => $canal,
            'accion' => $accion,
            'entidad' => $entidad,
            'entidad_id' => $entidadId,
            'antes' => $antes === null ? null : json_encode($antes, JSON_UNESCAPED_UNICODE),
            'despues' => $despues === null ? null : json_encode($despues, JSON_UNESCAPED_UNICODE),
            'ip' => $ip,
        ]);
    }
}
