<?php

namespace Tests;

use Illuminate\Support\Facades\DB;

/** Datos ficticios para las pruebas (números 519000000xx, placas ZZZ). */
trait DatosDePrueba
{
    private static int $secuencia = 0;

    protected function crearPersona(array $atributos = []): int
    {
        return (int) DB::table('iam.personas')->insertGetId(array_merge([
            'nombre' => 'Persona Prueba '.(++self::$secuencia),
            'es_prueba' => true,
        ], $atributos));
    }

    protected function crearIdentidad(int $personaId): int
    {
        do {   // número ficticio 519000xxxxx que no exista todavía
            $numero = '519000'.str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
        } while (DB::table('iam.identidades')->where('identificador', $numero)->exists());

        return (int) DB::table('iam.identidades')->insertGetId([
            'persona_id' => $personaId,
            'canal' => 'whatsapp',
            'tipo' => 'phone',
            'identificador' => $numero,
        ]);
    }

    protected function crearFundo(string $codigo): int
    {
        return (int) DB::table('transporte.fundos')->insertGetId([
            'codigo' => $codigo, 'nombre' => "Fundo {$codigo}",
            // prefijo único derivado del código (antes aleatorio: dos fundos de una prueba podían repetirlo)
            'prefijo_viaje' => 'Z'.strtoupper(substr(md5($codigo), 0, 4)),
        ]);
    }

    protected function asignarRol(int $personaId, string $rol, ?int $fundoId = null, array $extra = []): void
    {
        DB::table('iam.persona_roles')->insert(array_merge(
            ['persona_id' => $personaId, 'rol' => $rol, 'fundo_id' => $fundoId], $extra));
    }

    protected function permisoExplicito(int $personaId, string $permiso, string $efecto, ?int $fundoId = null): void
    {
        DB::table('iam.persona_permisos')->insert([
            'persona_id' => $personaId, 'permiso' => $permiso, 'efecto' => $efecto, 'fundo_id' => $fundoId,
        ]);
    }

    /** Encola un mensaje de salida listo para enviar y devuelve su id. */
    protected function encolar(int $personaId, int $identidadId, bool $esPrueba = true, array $extra = []): int
    {
        $ref = 'prueba:'.bin2hex(random_bytes(6));

        return (int) DB::table('notif.mensajes_salida')->insertGetId(array_merge([
            'tipo_codigo' => 'viaje.salida',
            'referencia' => $ref,
            'persona_id' => $personaId,
            'identidad_id' => $identidadId,
            'canal' => 'whatsapp',
            'cuerpo' => 'Mensaje de prueba',
            'es_prueba' => $esPrueba,
            'dedupe_key' => "viaje.salida|{$ref}|{$personaId}",
        ], $extra));
    }
}
