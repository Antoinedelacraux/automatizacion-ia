<?php

namespace App\Dominio\Plantillas;

use App\Dominio\Auditoria\Auditor;
use App\Dominio\Permisos\EvaluadorPermisos;
use App\Dominio\Viajes\DatosViaje;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Versiones de plantillas (ADR-009): cada guardado crea un borrador inmutable; publicar lo activa (una sola versión
 * publicada por plantilla); restaurar crea un borrador nuevo con el contenido de una versión anterior.
 *
 * Con actor (panel): editar exige panel.plantillas.editar; publicar y restaurar, panel.plantillas.publicar; el envío
 * de prueba, panel.plantillas.prueba. Sin IA en ningún caso (CA-T08).
 */
class ServicioPlantillas
{
    public const PREFIJO_PRUEBA = "🧪 MENSAJE DE PRUEBA\n";

    public function __construct(
        private readonly MotorPlantillas $motor,
        private readonly Auditor $auditor,
        private readonly EvaluadorPermisos $permisos,
    ) {}

    /** @throws PlantillaInvalida */
    public function guardarBorrador(int $plantillaId, string $cuerpo, ?string $fragmentoLote = null, ?string $nota = null,
                                    ?int $actorId = null, string $canal = 'panel', ?string $ip = null): int
    {
        $this->exigir($actorId, 'panel.plantillas.editar');

        return $this->nuevaVersion($plantillaId, $cuerpo, $fragmentoLote, $nota, $actorId, $canal, $ip);
    }

    public function publicar(int $versionId, ?int $actorId = null, string $canal = 'panel', ?string $ip = null): void
    {
        $this->exigir($actorId, 'panel.plantillas.publicar');

        DB::transaction(function () use ($versionId, $actorId, $canal, $ip) {
            // Orden de bloqueo fijo (plantilla → versión), igual que nuevaVersion, para evitar interbloqueos.
            $plantillaId = DB::table('notif.plantilla_versiones')->where('id', $versionId)->value('plantilla_id')
                ?? throw new PlantillaInvalida(["No existe la versión {$versionId}."]);
            $p = DB::table('notif.plantillas')->where('id', $plantillaId)->lockForUpdate()->first();
            $v = DB::table('notif.plantilla_versiones')->where('id', $versionId)->lockForUpdate()->first();
            if ($v->estado === 'publicada') {
                return;   // ya publicada: nada que hacer
            }
            if ($v->estado !== 'borrador') {
                throw new PlantillaInvalida(['Solo se publica un borrador; para volver a una versión anterior, restáurala.']);
            }

            // revalidar: el catálogo pudo cambiar desde que se guardó el borrador
            $errores = $this->motor->validar($p->tipo_codigo, $v->cuerpo, $v->fragmento_lote);
            if ($errores !== []) {
                throw new PlantillaInvalida($errores);
            }

            DB::table('notif.plantilla_versiones')
                ->where('plantilla_id', $v->plantilla_id)->where('estado', 'publicada')->where('id', '<>', $versionId)
                ->update(['estado' => 'archivada']);
            DB::table('notif.plantilla_versiones')->where('id', $versionId)->update(['estado' => 'publicada']);
            DB::table('notif.plantillas')->where('id', $v->plantilla_id)->update(['version_publicada_id' => $versionId]);

            $this->auditor->registrar('plantilla.publicar', 'notif.plantillas', (string) $v->plantilla_id,
                ['version_publicada_id' => $p->version_publicada_id], ['version_publicada_id' => $versionId],
                $actorId, $canal, $ip);
        });
    }

    /** Crea un borrador nuevo con el contenido de una versión anterior (CA-T04). */
    public function restaurar(int $versionId, ?int $actorId = null, string $canal = 'panel', ?string $ip = null): int
    {
        $this->exigir($actorId, 'panel.plantillas.publicar');
        $v = DB::table('notif.plantilla_versiones')->where('id', $versionId)->first()
            ?? throw new PlantillaInvalida(["No existe la versión {$versionId}."]);

        return $this->nuevaVersion((int) $v->plantilla_id, $v->cuerpo, $v->fragmento_lote,
            "Restaurada desde la versión {$v->version}", $actorId, $canal, $ip, siempre: true);
    }

    /**
     * Plantilla propia de un rol (audiencia, CA-T05): nace como borrador con el contenido publicado de la general.
     *
     * @return int id de la plantilla
     */
    public function crearParaRol(string $tipo, string $rol, int $actorId, ?string $ip = null): int
    {
        $this->exigir($actorId, 'panel.plantillas.editar');
        $tipoFila = DB::table('notif.tipos')->where('codigo', $tipo)->where('activo', true)->first()
            ?? throw new PlantillaInvalida(['El tipo de notificación no existe o está inactivo.']);
        $rolFila = DB::table('iam.roles')->where('codigo', $rol)->first()
            ?? throw new PlantillaInvalida(['El rol no existe.']);
        $general = DB::table('notif.plantillas as p')->join('notif.plantilla_versiones as v', 'v.id', '=', 'p.version_publicada_id')
            ->where('p.tipo_codigo', $tipo)->whereNull('p.rol_codigo')->where('p.canal', 'whatsapp')
            ->first(['v.cuerpo', 'v.fragmento_lote'])
            ?? throw new PlantillaInvalida(['El tipo no tiene una plantilla general publicada para copiar.']);
        if (DB::table('notif.plantillas')->where('tipo_codigo', $tipo)->where('rol_codigo', $rol)->where('canal', 'whatsapp')->exists()) {
            throw new PlantillaInvalida(["Ya existe una plantilla de «{$tipoFila->nombre}» para el rol {$rolFila->nombre}."]);
        }

        try {
            return $this->crearPlantillaDeRol($tipo, $rol, $tipoFila, $rolFila, $general, $actorId, $ip);
        } catch (UniqueConstraintViolationException) {
            throw new PlantillaInvalida(["Ya existe una plantilla de «{$tipoFila->nombre}» para el rol {$rolFila->nombre}."]);
        }
    }

    private function crearPlantillaDeRol(string $tipo, string $rol, object $tipoFila, object $rolFila, object $general, int $actorId, ?string $ip): int
    {
        return DB::transaction(function () use ($tipo, $rol, $tipoFila, $rolFila, $general, $actorId, $ip) {
            $id = (int) DB::table('notif.plantillas')->insertGetId([
                'tipo_codigo' => $tipo, 'rol_codigo' => $rol, 'canal' => 'whatsapp',
                'nombre' => "{$tipoFila->nombre} ({$rolFila->nombre})",
            ]);
            $this->auditor->registrar('plantilla.crear', 'notif.plantillas', (string) $id, null,
                ['tipo_codigo' => $tipo, 'rol_codigo' => $rol], $actorId, 'panel', $ip);
            $this->nuevaVersion($id, $general->cuerpo, $general->fragmento_lote, 'Copia de la plantilla general', $actorId, 'panel', $ip);

            return $id;
        });
    }

    /** Última versión (borrador o no) para abrir el editor. */
    public function ultimaVersion(int $plantillaId): ?object
    {
        return DB::table('notif.plantilla_versiones')->where('plantilla_id', $plantillaId)->orderByDesc('version')->first();
    }

    /**
     * Vista previa sin guardar (CA-T02, CA-T07): errores de validación y el texto generado con datos de ejemplo o, si se
     * indica, con los de un viaje real que el actor puede ver.
     *
     * @return array{errores: list<string>, texto: ?string, caracteres: int, origen: string}
     */
    public function vistaPrevia(string $tipo, string $cuerpo, ?string $fragmentoLote, ?string $viajeId = null, ?int $actorId = null): array
    {
        $errores = $this->motor->validar($tipo, $cuerpo, $fragmentoLote);
        $datos = $this->motor->datosEjemplo($tipo);
        $origen = 'Datos de ejemplo';
        if ($viajeId !== null && $viajeId !== '') {
            $viaje = $this->viajeVisible($viajeId, $actorId);
            if ($viaje === null) {
                $errores[] = 'No puedes usar ese viaje: no existe o no tienes permiso sobre su fundo.';
            } else {
                $datos = array_merge($datos, DatosViaje::de($viajeId));
                $origen = "Viaje {$viaje->codigo}";
            }
        }
        if ($errores !== []) {
            return ['errores' => $errores, 'texto' => null, 'caracteres' => 0, 'origen' => $origen];
        }
        $texto = $this->motor->renderizar($cuerpo, $fragmentoLote, $datos);
        if (mb_strlen($texto) > MotorPlantillas::MAX_CARACTERES) {
            $errores[] = 'El mensaje generado supera los '.MotorPlantillas::MAX_CARACTERES.' caracteres de WhatsApp.';
        }

        return ['errores' => $errores, 'texto' => $texto, 'caracteres' => mb_strlen($texto), 'origen' => $origen];
    }

    /**
     * Encola un mensaje de prueba de una versión para una persona marcada como de prueba (CA-T06). Pasa por la cola
     * como cualquier envío: en dry_run queda «simulado» y en allowlist solo llega a personas de prueba. Usa solo datos
     * de ejemplo: un viaje real llevaría datos personales de terceros (conductor, licencia) a ese número (Ley 29733).
     * Idempotente por minuto: un doble clic no encola dos pruebas iguales.
     *
     * @return int id del mensaje encolado
     */
    public function enviarPrueba(int $versionId, int $personaId, int $actorId, ?string $ip = null): int
    {
        $this->exigir($actorId, 'panel.plantillas.prueba');
        $v = DB::table('notif.plantilla_versiones as v')->join('notif.plantillas as p', 'p.id', '=', 'v.plantilla_id')
            ->where('v.id', $versionId)->first(['v.id', 'v.version', 'v.cuerpo', 'v.fragmento_lote', 'p.id as plantilla_id', 'p.tipo_codigo', 'p.canal'])
            ?? throw new PlantillaInvalida(['La versión no existe.']);
        $persona = DB::table('iam.personas')->where('id', $personaId)->first(['activo', 'es_prueba']);
        if ($persona === null || ! $persona->activo || ! $persona->es_prueba) {
            throw new PlantillaInvalida(['El envío de prueba solo puede ir a una persona activa marcada como de prueba.']);
        }
        $identidad = DB::table('iam.identidades')->where('persona_id', $personaId)->where('canal', $v->canal)
            ->where('activo', true)->where('es_destino', true)->orderBy('id')->first(['id']);
        if ($identidad === null) {
            throw new PlantillaInvalida(['Esa persona no tiene un número activo que reciba mensajes.']);
        }
        $previa = $this->vistaPrevia($v->tipo_codigo, $v->cuerpo, $v->fragmento_lote);
        if ($previa['errores'] !== []) {
            throw new PlantillaInvalida($previa['errores']);
        }
        $cuerpo = self::PREFIJO_PRUEBA.$previa['texto'];
        if (mb_strlen($cuerpo) > MotorPlantillas::MAX_CARACTERES) {
            throw new PlantillaInvalida(['Con el aviso de prueba, el mensaje supera los '.MotorPlantillas::MAX_CARACTERES.' caracteres de WhatsApp.']);
        }

        return DB::transaction(function () use ($v, $personaId, $identidad, $cuerpo, $actorId, $ip) {
            $minuto = intdiv(time(), 60);
            $clave = "prueba|v{$v->id}|{$personaId}|{$minuto}";
            DB::table('notif.mensajes_salida')->insertOrIgnore([
                'tipo_codigo' => $v->tipo_codigo,
                'referencia' => "prueba:v{$v->id}:{$minuto}",
                'persona_id' => $personaId,
                'identidad_id' => $identidad->id,
                'canal' => $v->canal,
                'prioridad' => 1,
                'plantilla_version_id' => $v->id,
                'cuerpo' => $cuerpo,
                'es_prueba' => true,
                'dedupe_key' => $clave,
                'max_intentos' => 1,
            ]);
            $id = (int) DB::table('notif.mensajes_salida')->where('dedupe_key', $clave)->value('id');
            if (! DB::table('core.audit_log')->where('accion', 'plantilla.prueba')->where('entidad_id', (string) $id)->exists()) {
                $this->auditor->registrar('plantilla.prueba', 'notif.mensajes_salida', (string) $id, null,
                    ['plantilla_id' => (int) $v->plantilla_id, 'version' => (int) $v->version, 'persona_id' => $personaId],
                    $actorId, 'panel', $ip);
            }

            return $id;
        });
    }

    /** Texto de la versión publicada de la plantilla de un tipo (y rol, si tiene una propia) con los datos dados. */
    public function generar(string $tipo, array $datos, ?string $rol = null, string $canal = 'whatsapp'): array
    {
        $fila = DB::table('notif.plantillas as p')
            ->join('notif.plantilla_versiones as v', 'v.id', '=', 'p.version_publicada_id')
            ->where('p.tipo_codigo', $tipo)->where('p.canal', $canal)
            ->where(fn ($q) => $q->whereNull('p.rol_codigo')->when($rol, fn ($q2) => $q2->orWhere('p.rol_codigo', $rol)))
            ->orderByRaw('p.rol_codigo IS NULL')   // la del rol primero
            ->first(['v.id', 'v.cuerpo', 'v.fragmento_lote']);
        if ($fila === null) {
            throw new \RuntimeException("No hay plantilla publicada para {$tipo}");
        }

        return ['version_id' => (int) $fila->id, 'texto' => $this->motor->renderizar($fila->cuerpo, $fila->fragmento_lote, $datos)];
    }

    // ------------------------------------------------------------------ internos

    /** Sin actor: uso interno (migraciones, pruebas, procesos). Con actor: se exige el permiso. */
    private function exigir(?int $actorId, string $permiso): void
    {
        if ($actorId !== null && ! $this->permisos->puede($actorId, $permiso)) {
            throw new PlantillaInvalida(["No tienes el permiso «{$permiso}»."]);
        }
    }

    /** Viaje que el actor puede ver (permiso viaje.ver sobre su fundo); sin actor, cualquiera. */
    private function viajeVisible(string $viajeId, ?int $actorId): ?object
    {
        if (! Str::isUuid($viajeId)) {
            return null;
        }
        $viaje = DB::table('transporte.viajes')->where('id', $viajeId)->first(['codigo', 'fundo_id']);
        if ($viaje === null || ($actorId !== null && ! $this->permisos->puede($actorId, 'viaje.ver', (int) $viaje->fundo_id))) {
            return null;
        }

        return $viaje;
    }

    /** Crea una versión borrador; si el contenido es igual a la última versión y no es una restauración, la reutiliza. */
    private function nuevaVersion(int $plantillaId, string $cuerpo, ?string $fragmentoLote, ?string $nota, ?int $actorId,
                                  string $canal, ?string $ip, bool $siempre = false): int
    {
        $plantilla = DB::table('notif.plantillas')->where('id', $plantillaId)->first()
            ?? throw new PlantillaInvalida(["No existe la plantilla {$plantillaId}."]);
        $fragmentoLote = $fragmentoLote === null || trim($fragmentoLote) === '' ? null : $fragmentoLote;
        $errores = $this->motor->validar($plantilla->tipo_codigo, $cuerpo, $fragmentoLote);
        if ($errores !== []) {
            throw new PlantillaInvalida($errores);
        }

        return DB::transaction(function () use ($plantillaId, $cuerpo, $fragmentoLote, $nota, $actorId, $canal, $ip, $siempre) {
            DB::table('notif.plantillas')->where('id', $plantillaId)->lockForUpdate()->first();
            $ultima = $this->ultimaVersion($plantillaId);
            if (! $siempre && $ultima !== null && $ultima->cuerpo === $cuerpo
                && $ultima->fragmento_lote === $fragmentoLote) {
                return (int) $ultima->id;   // sin cambios: no se crea otra versión igual
            }
            $version = (int) ($ultima->version ?? 0) + 1;
            $id = (int) DB::table('notif.plantilla_versiones')->insertGetId([
                'plantilla_id' => $plantillaId, 'version' => $version, 'cuerpo' => $cuerpo,
                'fragmento_lote' => $fragmentoLote, 'estado' => 'borrador', 'nota' => $nota, 'creado_por' => $actorId,
            ]);
            $this->auditor->registrar('plantilla.borrador', 'notif.plantilla_versiones', (string) $id, null,
                ['plantilla_id' => $plantillaId, 'version' => $version], $actorId, $canal, $ip);

            return $id;
        });
    }
}
