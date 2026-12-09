<?php

namespace App\Dominio\Catalogos;

use App\Dominio\Auditoria\Auditor;
use App\Dominio\DatosInvalidos;
use App\Dominio\Permisos\EvaluadorPermisos;
use App\Dominio\Texto\Normalizador;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Catálogos (panel.catalogos): fundos, destinos, rutas, variedades, vehículos y conductores. Normaliza como lo hace el
 * registro por WhatsApp (códigos y alias en mayúsculas sin tildes, placas y licencias sin separadores), valida
 * unicidad y audita. Sin borrado físico: se desactiva (los viajes los referencian).
 */
class ServicioCatalogos
{
    public const TABLAS = [
        'fundo' => 'transporte.fundos', 'destino' => 'transporte.destinos', 'ruta' => 'transporte.rutas',
        'variedad' => 'transporte.variedades', 'vehiculo' => 'transporte.vehiculos', 'conductor' => 'transporte.conductores',
    ];

    public function __construct(
        private readonly EvaluadorPermisos $permisos,
        private readonly Auditor $auditor,
    ) {}

    /** @return int id del registro */
    public function guardar(string $tipo, ?int $id, array $datos, int $actorId, ?string $ip = null): int
    {
        if (! $this->permisos->puede($actorId, 'panel.catalogos')) {
            throw DatosInvalidos::en('', 'No tienes permiso para gestionar catálogos.');
        }
        $tabla = self::TABLAS[$tipo] ?? throw new \InvalidArgumentException("Catálogo desconocido: {$tipo}");
        $fila = match ($tipo) {
            'fundo' => $this->fundo($datos),
            'destino', 'variedad' => $this->conAlias($datos),
            'ruta' => $this->ruta($datos),
            'vehiculo' => $this->vehiculo($datos),
            'conductor' => $this->conductor($datos),
        };
        $this->unicos($tipo, $tabla, $id, $fila);

        try {
            return $this->guardarFila($tipo, $tabla, $id, $fila, $actorId, $ip);
        } catch (UniqueConstraintViolationException) {
            throw DatosInvalidos::en('', 'Otro usuario acaba de guardar un registro igual. Revisa la lista y vuelve a intentarlo.');
        }
    }

    private function guardarFila(string $tipo, string $tabla, ?int $id, array $fila, int $actorId, ?string $ip): int
    {
        return DB::transaction(function () use ($tipo, $tabla, $id, $fila, $actorId, $ip) {
            $antes = $id === null ? null : DB::table($tabla)->where('id', $id)->lockForUpdate()->first();
            if ($id !== null && $antes === null) {
                throw DatosInvalidos::en('', 'El registro no existe.');
            }
            $guardar = array_map(fn ($v) => is_array($v) ? self::arregloPg($v) : $v, $fila);
            if ($id === null) {
                $id = (int) DB::table($tabla)->insertGetId($guardar);
            } else {
                DB::table($tabla)->where('id', $id)->update($guardar);
            }
            $this->auditor->registrar($antes === null ? "{$tipo}.crear" : "{$tipo}.editar", $tabla, (string) $id,
                $antes === null ? null : (array) $antes, $fila, $actorId, 'panel', $ip);

            return $id;
        });
    }

    public static function arregloPg(array $valores): string
    {
        return '{'.implode(',', array_map(fn ($v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $valores)).'}';
    }

    public static function leerArregloPg(?string $valor): array
    {
        if ($valor === null || $valor === '{}' || $valor === '') {
            return [];
        }
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|([^,{}]+)/', $valor, $m, PREG_SET_ORDER);

        return array_map(fn ($x) => isset($x[2]) && $x[2] !== '' ? $x[2] : stripcslashes($x[1]), $m);
    }

    private static function codigo(mixed $v): string
    {
        return str_replace(' ', '_', Normalizador::clave((string) $v));
    }

    /** @return list<string> */
    private static function alias(mixed $v): array
    {
        $lista = is_array($v) ? $v : preg_split('/[,;\n]/', (string) $v);
        $alias = array_values(array_unique(array_filter(array_map(fn ($a) => Normalizador::clave((string) $a), $lista))));
        foreach ($alias as $a) {
            if (mb_strlen($a) > 60) {
                throw DatosInvalidos::en('alias', 'Cada alias puede tener hasta 60 caracteres.');
            }
        }

        return $alias;
    }

    private function base(array $d): array
    {
        $codigo = self::codigo($d['codigo'] ?? '');
        $nombre = preg_replace('/\s+/u', ' ', trim((string) ($d['nombre'] ?? ''))) ?? '';
        $errores = [];
        if (! preg_match('/^[A-Z0-9_]{2,30}$/', $codigo)) {
            $errores['codigo'] = 'El código debe tener de 2 a 30 letras, números o guiones bajos.';
        }
        if (mb_strlen($nombre) < 2 || mb_strlen($nombre) > 120) {
            $errores['nombre'] = 'El nombre debe tener entre 2 y 120 caracteres.';
        }
        if ($errores !== []) {
            throw new DatosInvalidos($errores);
        }

        return ['codigo' => $codigo, 'nombre' => $nombre, 'activo' => (bool) ($d['activo'] ?? true)];
    }

    private function conAlias(array $d): array
    {
        return $this->base($d) + ['alias' => self::alias($d['alias'] ?? [])];
    }

    private function fundo(array $d): array
    {
        $f = $this->conAlias($d);
        $prefijo = Normalizador::clave((string) ($d['prefijo_viaje'] ?? ''));
        if (! preg_match('/^[A-Z]{2,4}$/', $prefijo)) {
            throw DatosInvalidos::en('prefijo_viaje', 'El prefijo del código de viaje debe tener de 2 a 4 letras (p. ej. PRC).');
        }

        return $f + ['prefijo_viaje' => $prefijo];
    }

    private function ruta(array $d): array
    {
        $min = filter_var($d['tiempo_estimado_min'] ?? null, FILTER_VALIDATE_INT);
        if ($min === false || $min < 1 || $min > 2880) {
            throw DatosInvalidos::en('tiempo_estimado_min', 'El tiempo estimado debe estar entre 1 y 2 880 minutos.');
        }
        foreach (['fundo_id' => 'transporte.fundos', 'destino_id' => 'transporte.destinos'] as $campo => $tabla) {
            if (! DB::table($tabla)->where('id', (int) ($d[$campo] ?? 0))->exists()) {
                throw DatosInvalidos::en($campo, 'Elige un valor del catálogo.');
            }
        }

        return ['fundo_id' => (int) $d['fundo_id'], 'destino_id' => (int) $d['destino_id'],
            'tiempo_estimado_min' => $min, 'activo' => (bool) ($d['activo'] ?? true)];
    }

    private function vehiculo(array $d): array
    {
        if (! Normalizador::placaValida((string) ($d['placa'] ?? ''))) {
            throw DatosInvalidos::en('placa', 'La placa debe tener de 5 a 8 letras y números (p. ej. F9J-813).');
        }
        $marca = trim((string) ($d['marca'] ?? ''));

        return ['placa' => Normalizador::placa($d['placa']), 'placa_display' => Normalizador::placaDisplay($d['placa']),
            'marca' => $marca === '' ? null : mb_substr(Normalizador::clave($marca), 0, 60), 'activo' => (bool) ($d['activo'] ?? true)];
    }

    private function conductor(array $d): array
    {
        $nombre = Normalizador::nombre((string) ($d['nombre'] ?? ''));
        $licencia = Normalizador::licencia((string) ($d['licencia'] ?? ''));
        $errores = [];
        if (mb_strlen($nombre) < 3 || mb_strlen($nombre) > 120) {
            $errores['nombre'] = 'El nombre debe tener entre 3 y 120 caracteres.';
        }
        if ($licencia !== '' && ! preg_match('/^[A-Z0-9]{5,15}$/', $licencia)) {
            $errores['licencia'] = 'La licencia debe tener de 5 a 15 letras y números.';
        }
        $persona = empty($d['persona_id']) ? null : (int) $d['persona_id'];
        if ($persona !== null && ! DB::table('iam.personas')->where('id', $persona)->exists()) {
            $errores['persona_id'] = 'La persona no existe.';
        }
        if ($errores !== []) {
            throw new DatosInvalidos($errores);
        }

        return ['nombre' => $nombre, 'licencia' => $licencia === '' ? null : $licencia, 'persona_id' => $persona,
            'activo' => (bool) ($d['activo'] ?? true)];
    }

    /** Unicidad con mensajes claros (la BD también la garantiza). */
    private function unicos(string $tipo, string $tabla, ?int $id, array $f): void
    {
        $columnas = match ($tipo) {
            'fundo' => ['codigo' => 'Ya existe un fundo con ese código.', 'prefijo_viaje' => 'Otro fundo ya usa ese prefijo.'],
            'destino', 'variedad' => ['codigo' => 'Ya existe un registro con ese código.'],
            'vehiculo' => ['placa' => 'Ya existe un vehículo con esa placa.'],
            'conductor' => ['licencia' => 'Ya existe un conductor con esa licencia.', 'persona_id' => 'Esa persona ya está vinculada a otro conductor.'],
            'ruta' => [],
        };
        foreach ($columnas as $col => $mensaje) {
            if ($f[$col] !== null && DB::table($tabla)->where($col, $f[$col])->when($id, fn ($q) => $q->where('id', '<>', $id))->exists()) {
                throw DatosInvalidos::en($col, $mensaje);
            }
        }
        if ($tipo === 'ruta' && DB::table($tabla)->where('fundo_id', $f['fundo_id'])->where('destino_id', $f['destino_id'])
            ->when($id, fn ($q) => $q->where('id', '<>', $id))->exists()) {
            throw DatosInvalidos::en('destino_id', 'Ya existe una ruta para ese fundo y destino.');
        }
        // un alias no puede coincidir con el código o alias de otro registro (el parser no sabría cuál elegir)
        if (in_array($tipo, ['fundo', 'destino', 'variedad'], true)) {
            foreach (array_merge([$f['codigo']], $f['alias']) as $valor) {
                $choque = DB::table($tabla)->when($id, fn ($q) => $q->where('id', '<>', $id))
                    ->where(fn ($q) => $q->where('codigo', $valor)->orWhereRaw('? = ANY(alias)', [$valor]))->exists();
                if ($choque) {
                    throw DatosInvalidos::en('alias', "«{$valor}» ya identifica a otro registro del catálogo.");
                }
            }
        }
    }
}
