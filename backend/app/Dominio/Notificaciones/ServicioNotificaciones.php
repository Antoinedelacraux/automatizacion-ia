<?php

namespace App\Dominio\Notificaciones;

use App\Dominio\Parametros\ServicioParametros;
use App\Dominio\Permisos\EvaluadorPermisos;
use App\Dominio\Plantillas\ServicioPlantillas;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Encola notificaciones en notif.mensajes_salida (RN-8). Nunca envía: el despachador de n8n las reclama.
 * Idempotente por dedupe_key = tipo|referencia|persona (RN-8.4). Sin IA: el texto sale de la plantilla publicada.
 */
class ServicioNotificaciones
{
    public function __construct(
        private readonly ServicioPlantillas $plantillas,
        private readonly EvaluadorPermisos $permisos,
        private readonly ServicioParametros $parametros,
    ) {}

    /**
     * Mensaje al actor de un evento (confirmación, pregunta, resultado). RN-8.2: no requiere permiso notif.*.
     * Usa la identidad por la que escribió si sigue activa; si no, su identidad de destino.
     *
     * @return bool true si se encoló (false si ya existía o no hay identidad de destino)
     */
    public function alActor(string $tipo, int $personaId, ?int $identidadId, string $referencia, array $datos, ?string $viajeId = null,
                            ?int $fundoId = null): bool
    {
        $identidad = $identidadId !== null
            ? DB::table('iam.identidades')->where('id', $identidadId)->where('activo', true)->first()
            : null;
        $identidad ??= $this->identidadDestino($personaId);
        if ($identidad === null) {
            return false;
        }

        return $this->encolar($tipo, $personaId, (int) $identidad->id, $identidad->canal, $referencia, $datos, $viajeId, $fundoId);
    }

    /**
     * Difusión a suscriptores (RN-8.1): suscripción activa al tipo y al fundo (o a todos), persona activa, permiso
     * notif.* sobre el fundo e identidad de destino activa. RN-8.3: el autor no recibe la difusión de su operación.
     *
     * @return int mensajes encolados
     */
    public function difundir(string $tipo, ?int $fundoId, string $referencia, array $datos, ?string $viajeId = null, ?int $excluirPersonaId = null): int
    {
        $tipoFila = $this->tipo($tipo);
        $personas = DB::table('notif.suscripciones as s')
            ->join('iam.personas as p', 'p.id', '=', 's.persona_id')
            ->where('s.tipo_codigo', $tipo)->where('s.activa', true)->where('p.activo', true)
            ->where(fn ($q) => $q->whereNull('s.fundo_id')->when($fundoId !== null, fn ($q2) => $q2->orWhere('s.fundo_id', $fundoId)))
            ->when($excluirPersonaId !== null, fn ($q) => $q->where('p.id', '<>', $excluirPersonaId))
            ->distinct()->pluck('p.id');

        $n = 0;
        foreach ($personas as $personaId) {
            $personaId = (int) $personaId;
            if ($tipoFila->permiso_requerido !== null
                && ! $this->permisos->puede($personaId, $tipoFila->permiso_requerido, $fundoId)) {
                continue;
            }
            $identidad = $this->identidadDestino($personaId);
            if ($identidad !== null
                && $this->encolar($tipo, $personaId, (int) $identidad->id, $identidad->canal, $referencia, $datos, $viajeId, $fundoId)) {
                $n++;
            }
        }

        return $n;
    }

    private function encolar(string $tipo, int $personaId, int $identidadId, string $canal, string $referencia,
                             array $datos, ?string $viajeId, ?int $fundoId = null): bool
    {
        $tipoFila = $this->tipo($tipo);
        $persona = DB::table('iam.personas')->where('id', $personaId)->first(['es_prueba']);
        $texto = $this->plantillas->generar($tipo, $datos, $this->rolConPlantilla($personaId, $tipo), $canal);

        $insertados = DB::table('notif.mensajes_salida')->insertOrIgnore([
            'tipo_codigo' => $tipo,
            'referencia' => $referencia,
            'viaje_id' => $viajeId,
            'persona_id' => $personaId,
            'identidad_id' => $identidadId,
            'canal' => $canal,
            'prioridad' => $tipoFila->prioridad,
            'plantilla_version_id' => $texto['version_id'],
            'cuerpo' => $texto['texto'],
            'es_prueba' => (bool) $persona->es_prueba,
            'dedupe_key' => "{$tipo}|{$referencia}|{$personaId}",
            'programado_para' => $tipoFila->respeta_horario ? $this->dentroDeHorario($fundoId) : DB::raw('now()'),
            'max_intentos' => (int) $this->parametros->valor('cola.max_intentos'),
        ]);

        return $insertados > 0;
    }

    /** RN-8.5: fuera del horario se programa para el inicio del siguiente (también lo usa el reintento manual). */
    public function dentroDeHorario(?int $fundoId): string
    {
        $h = (array) $this->parametros->valor('notificaciones.horario', $fundoId);
        $ahora = CarbonImmutable::now('America/Lima');
        [$hi, $mi] = array_map('intval', explode(':', $h['inicio'] ?? '06:00'));
        [$hf, $mf] = array_map('intval', explode(':', $h['fin'] ?? '21:00'));
        $inicio = $ahora->setTime($hi, $mi);
        $fin = $ahora->setTime($hf, $mf);
        if ($ahora->lessThan($inicio)) {
            return $inicio->toIso8601String();
        }
        if ($ahora->greaterThanOrEqualTo($fin)) {
            return $inicio->addDay()->toIso8601String();
        }

        return $ahora->toIso8601String();
    }

    private function identidadDestino(int $personaId): ?object
    {
        return DB::table('iam.identidades')
            ->where('persona_id', $personaId)->where('activo', true)->where('es_destino', true)
            ->orderByRaw("canal = 'whatsapp' DESC")->orderBy('id')->first();
    }

    /** RN-8.6: la plantilla de la audiencia (rol) del destinatario si existe; si no, la general. */
    private function rolConPlantilla(int $personaId, string $tipo): ?string
    {
        return DB::table('iam.persona_roles as pr')
            ->join('notif.plantillas as pl', 'pl.rol_codigo', '=', 'pr.rol')
            ->where('pr.persona_id', $personaId)->where('pl.tipo_codigo', $tipo)->whereNotNull('pl.version_publicada_id')
            ->where('pr.vigente_desde', '<=', DB::raw('current_date'))
            ->where(fn ($q) => $q->whereNull('pr.vigente_hasta')->orWhere('pr.vigente_hasta', '>=', DB::raw('current_date')))
            ->orderBy('pr.rol')->value('pr.rol');
    }

    private function tipo(string $codigo): object
    {
        return DB::table('notif.tipos')->where('codigo', $codigo)->where('activo', true)->first()
            ?? throw new \InvalidArgumentException("Tipo de notificación desconocido o inactivo: {$codigo}");
    }
}
