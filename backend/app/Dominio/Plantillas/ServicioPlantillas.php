<?php

namespace App\Dominio\Plantillas;

use App\Dominio\Auditoria\Auditor;
use Illuminate\Support\Facades\DB;

/**
 * Versiones de plantillas (ADR-009): cada guardado crea un borrador inmutable; publicar lo activa (una sola versión
 * publicada por plantilla); restaurar crea un borrador nuevo con el contenido de una versión anterior.
 */
class ServicioPlantillas
{
    public function __construct(
        private readonly MotorPlantillas $motor,
        private readonly Auditor $auditor,
    ) {}

    /** @throws PlantillaInvalida */
    public function guardarBorrador(int $plantillaId, string $cuerpo, ?string $fragmentoLote = null, ?string $nota = null,
                                    ?int $actorId = null, string $canal = 'panel', ?string $ip = null): int
    {
        $plantilla = $this->plantilla($plantillaId);
        $errores = $this->motor->validar($plantilla->tipo_codigo, $cuerpo, $fragmentoLote);
        if ($errores !== []) {
            throw new PlantillaInvalida($errores);
        }

        return DB::transaction(function () use ($plantillaId, $cuerpo, $fragmentoLote, $nota, $actorId, $canal, $ip) {
            DB::table('notif.plantillas')->where('id', $plantillaId)->lockForUpdate()->first();
            $version = (int) DB::table('notif.plantilla_versiones')->where('plantilla_id', $plantillaId)->max('version') + 1;
            $id = (int) DB::table('notif.plantilla_versiones')->insertGetId([
                'plantilla_id' => $plantillaId, 'version' => $version, 'cuerpo' => $cuerpo,
                'fragmento_lote' => $fragmentoLote, 'estado' => 'borrador', 'nota' => $nota, 'creado_por' => $actorId,
            ]);
            $this->auditor->registrar('plantilla.borrador', 'notif.plantilla_versiones', (string) $id, null,
                ['plantilla_id' => $plantillaId, 'version' => $version], $actorId, $canal, $ip);

            return $id;
        });
    }

    public function publicar(int $versionId, ?int $actorId = null, string $canal = 'panel', ?string $ip = null): void
    {
        DB::transaction(function () use ($versionId, $actorId, $canal, $ip) {
            // Orden de bloqueo fijo (plantilla → versión), igual que guardarBorrador, para evitar interbloqueos.
            $plantillaId = DB::table('notif.plantilla_versiones')->where('id', $versionId)->value('plantilla_id')
                ?? throw new \InvalidArgumentException("No existe la versión {$versionId}");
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

    /** Crea un borrador nuevo con el contenido de una versión anterior. */
    public function restaurar(int $versionId, ?int $actorId = null, string $canal = 'panel', ?string $ip = null): int
    {
        $v = DB::table('notif.plantilla_versiones')->where('id', $versionId)->first()
            ?? throw new \InvalidArgumentException("No existe la versión {$versionId}");

        return $this->guardarBorrador($v->plantilla_id, $v->cuerpo, $v->fragmento_lote,
            "Restaurada desde la versión {$v->version}", $actorId, $canal, $ip);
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

    private function plantilla(int $id): object
    {
        return DB::table('notif.plantillas')->where('id', $id)->first()
            ?? throw new \InvalidArgumentException("No existe la plantilla {$id}");
    }
}
