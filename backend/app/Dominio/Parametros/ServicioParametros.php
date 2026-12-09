<?php

namespace App\Dominio\Parametros;

use App\Dominio\Auditoria\Auditor;
use Illuminate\Support\Facades\DB;

/**
 * Parámetros operativos con alcance (ADR-012): ruta → destino → fundo → global → valor por defecto.
 * La resolución usa la función SQL config.valor (una sola implementación). Todo cambio se audita (CA-K08).
 */
class ServicioParametros
{
    private const ALCANCES = ['fundo' => 'fundo_id', 'destino' => 'destino_id', 'ruta' => 'ruta_id'];

    /** Parámetros json que deben ser listas de enteros: clave => [mínimo, máximo] por elemento. */
    private const LISTAS_DE_ENTEROS = ['cola.backoff_s' => [1, 86400]];

    public function __construct(private readonly Auditor $auditor) {}

    public function valor(string $clave, ?int $fundoId = null, ?int $destinoId = null, ?int $rutaId = null): mixed
    {
        $fila = DB::selectOne('SELECT config.valor(?, ?, ?, ?)::text AS v', [$clave, $fundoId, $destinoId, $rutaId]);
        if ($fila === null || $fila->v === null) {
            throw new ParametroInvalido("Parámetro desconocido: {$clave}");
        }

        return json_decode($fila->v, true);
    }

    /**
     * Guarda (crea o reemplaza) un valor en un alcance. $alcance: [] (global) o ['fundo' => id] | ['destino' => id]
     * | ['ruta' => id]. Devuelve el valor guardado.
     */
    public function guardar(string $clave, mixed $valor, array $alcance = [], ?int $actorId = null,
                            string $canal = 'panel', ?string $ip = null): mixed
    {
        $def = $this->definicion($clave);
        [$columna, $id, $nombreAlcance] = $this->validarAlcance($def, $alcance);
        $valor = $this->validarValor($def, $valor);

        return DB::transaction(function () use ($clave, $valor, $columna, $id, $nombreAlcance, $actorId, $canal, $ip) {
            $antes = $this->filaAlcance($clave, $columna, $id, lockForUpdate: true);

            DB::statement(
                'INSERT INTO config.parametros (clave, fundo_id, destino_id, ruta_id, valor, updated_by, updated_at)
                 VALUES (?, ?, ?, ?, ?::jsonb, ?, now())
                 ON CONFLICT (clave, fundo_id, destino_id, ruta_id)
                 DO UPDATE SET valor = EXCLUDED.valor, updated_by = EXCLUDED.updated_by, updated_at = now()',
                [$clave, $columna === 'fundo_id' ? $id : null, $columna === 'destino_id' ? $id : null,
                 $columna === 'ruta_id' ? $id : null, json_encode($valor, JSON_UNESCAPED_UNICODE), $actorId],
            );

            $this->auditor->registrar('parametro.cambiar', 'config.parametros', $this->entidadId($clave, $nombreAlcance, $id),
                $antes === null ? null : ['valor' => json_decode($antes->valor, true)], ['valor' => $valor],
                $actorId, $canal, $ip);

            return $valor;
        });
    }

    /** Quita el valor de un alcance para que vuelva a heredarse del nivel superior. */
    public function restablecer(string $clave, array $alcance = [], ?int $actorId = null,
                                string $canal = 'panel', ?string $ip = null): void
    {
        $def = $this->definicion($clave);
        [$columna, $id, $nombreAlcance] = $this->validarAlcance($def, $alcance);

        DB::transaction(function () use ($clave, $columna, $id, $nombreAlcance, $actorId, $canal, $ip) {
            $antes = $this->filaAlcance($clave, $columna, $id, lockForUpdate: true);
            if ($antes === null) {
                return;
            }
            DB::table('config.parametros')->where('id', $antes->id)->delete();
            $this->auditor->registrar('parametro.restablecer', 'config.parametros', $this->entidadId($clave, $nombreAlcance, $id),
                ['valor' => json_decode($antes->valor, true)], null, $actorId, $canal, $ip);
        });
    }

    private function definicion(string $clave): object
    {
        $def = DB::table('config.definiciones')->where('clave', $clave)->first();
        if ($def === null) {
            throw new ParametroInvalido("Parámetro desconocido: {$clave}");
        }
        $def->alcances = $this->arregloPg($def->alcances);

        return $def;
    }

    /** @return array{0:?string,1:?int,2:string} columna, id y nombre del alcance */
    private function validarAlcance(object $def, array $alcance): array
    {
        $alcance = array_filter($alcance, fn ($v) => $v !== null);
        if (count($alcance) > 1) {
            throw new ParametroInvalido('Un valor solo puede tener un alcance (fundo, destino o ruta).');
        }
        if ($alcance === []) {
            if (! in_array('global', $def->alcances, true)) {
                throw new ParametroInvalido("{$def->clave} no admite un valor global.");
            }

            return [null, null, 'global'];
        }
        $nombre = array_key_first($alcance);
        if (! isset(self::ALCANCES[$nombre]) || ! in_array($nombre, $def->alcances, true)) {
            throw new ParametroInvalido("{$def->clave} no admite el alcance «{$nombre}».");
        }

        return [self::ALCANCES[$nombre], (int) $alcance[$nombre], $nombre];
    }

    private function validarValor(object $def, mixed $valor): mixed
    {
        $error = fn (string $m) => new ParametroInvalido("{$def->clave}: {$m}");

        $valor = match ($def->tipo) {
            'entero' => filter_var($valor, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
                ?? throw $error('debe ser un número entero.'),
            'decimal' => is_numeric($valor) ? (float) $valor : throw $error('debe ser un número.'),
            'booleano' => is_bool($valor) ? $valor
                : (filter_var($valor, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? throw $error('debe ser sí o no.')),
            'texto' => is_string($valor) ? $valor : throw $error('debe ser texto.'),
            'hora' => is_string($valor) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $valor) ? $valor
                : throw $error('debe tener el formato HH:MM.'),
            'json' => is_array($valor) ? $valor : (is_string($valor) && is_array($d = json_decode($valor, true)) ? $d
                : throw $error('debe ser JSON válido (lista u objeto).')),
            default => throw $error("tipo desconocido {$def->tipo}."),
        };

        if ($def->tipo === 'json' && isset(self::LISTAS_DE_ENTEROS[$clave = $def->clave])) {
            [$min, $max] = self::LISTAS_DE_ENTEROS[$clave];
            if (! array_is_list($valor) || $valor === []
                || array_filter($valor, fn ($n) => ! is_int($n) || $n < $min || $n > $max) !== []) {
                throw $error("debe ser una lista de enteros entre {$min} y {$max}.");
            }
        }

        if (in_array($def->tipo, ['entero', 'decimal'], true)) {
            if ($def->minimo !== null && $valor < (float) $def->minimo) {
                throw $error("el mínimo es {$def->minimo}.");
            }
            if ($def->maximo !== null && $valor > (float) $def->maximo) {
                throw $error("el máximo es {$def->maximo}.");
            }
        }

        return $valor;
    }

    private function filaAlcance(string $clave, ?string $columna, ?int $id, bool $lockForUpdate = false): ?object
    {
        $q = DB::table('config.parametros')->where('clave', $clave);
        foreach (self::ALCANCES as $col) {
            $col === $columna ? $q->where($col, $id) : $q->whereNull($col);
        }

        return ($lockForUpdate ? $q->lockForUpdate() : $q)->first();
    }

    private function entidadId(string $clave, string $alcance, ?int $id): string
    {
        return $alcance === 'global' ? "{$clave}@global" : "{$clave}@{$alcance}:{$id}";
    }

    /** Convierte un arreglo de PostgreSQL ("{global,fundo}") en un arreglo de PHP. */
    private function arregloPg(string|array|null $v): array
    {
        if (is_array($v)) {
            return $v;
        }

        return $v === null || $v === '{}' ? [] : explode(',', trim($v, '{}'));
    }
}
