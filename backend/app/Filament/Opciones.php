<?php

namespace App\Filament;

use Illuminate\Support\Facades\DB;

/** Opciones de los selectores del panel (catálogos activos primero; los inactivos se marcan). */
final class Opciones
{
    public static function fundos(): array
    {
        return DB::table('transporte.fundos')->orderByDesc('activo')->orderBy('codigo')->get()
            ->mapWithKeys(fn ($f) => [$f->id => $f->codigo.($f->activo ? '' : ' (inactivo)')])->all();
    }

    public static function destinos(): array
    {
        return DB::table('transporte.destinos')->orderByDesc('activo')->orderBy('codigo')->get()
            ->mapWithKeys(fn ($d) => [$d->id => $d->codigo.($d->activo ? '' : ' (inactivo)')])->all();
    }

    public static function rutas(): array
    {
        return DB::table('transporte.rutas as r')->join('transporte.fundos as f', 'f.id', '=', 'r.fundo_id')
            ->join('transporte.destinos as d', 'd.id', '=', 'r.destino_id')->orderBy('f.codigo')->orderBy('d.codigo')
            ->get(['r.id', 'f.codigo as fundo', 'd.codigo as destino'])
            ->mapWithKeys(fn ($r) => [$r->id => "{$r->fundo} → {$r->destino}"])->all();
    }

    public static function roles(): array
    {
        return DB::table('iam.roles')->orderBy('nombre')->pluck('nombre', 'codigo')->all();
    }

    public static function permisos(): array
    {
        return DB::table('iam.permisos')->orderBy('modulo')->orderBy('codigo')->get()
            ->mapWithKeys(fn ($p) => [$p->codigo => "{$p->codigo} — {$p->descripcion}"])->all();
    }

    public static function tiposSuscribibles(): array
    {
        return DB::table('notif.tipos')->where('admite_suscripcion', true)->where('activo', true)->orderBy('prioridad')
            ->pluck('nombre', 'codigo')->all();
    }

    public static function personas(): array
    {
        return DB::table('iam.personas')->where('activo', true)->orderBy('nombre')->pluck('nombre', 'id')->all();
    }

    /** Viajes recientes de los fundos en los que la persona tiene viaje.ver (para vistas previas). */
    public static function viajesVisibles(int $personaId): array
    {
        // una vez por petición: el selector se vuelve a evaluar en cada actualización en vivo del formulario
        $fundos = once(function () use ($personaId) {
            $evaluador = app(\App\Dominio\Permisos\EvaluadorPermisos::class);

            return DB::table('transporte.fundos')->pluck('id')
                ->filter(fn ($f) => $evaluador->puede($personaId, 'viaje.ver', (int) $f))->values()->all();
        });

        return DB::table('transporte.viajes')->whereIn('fundo_id', $fundos)->orderByDesc('fecha_salida')->limit(100)
            ->pluck('codigo', 'id')->all();
    }

    /** Personas de prueba activas con número que recibe mensajes. */
    public static function personasDePrueba(): array
    {
        return DB::table('iam.personas as p')->where('p.activo', true)->where('p.es_prueba', true)
            ->whereExists(fn ($q) => $q->from('iam.identidades as i')->whereColumn('i.persona_id', 'p.id')
                ->where('i.activo', true)->where('i.es_destino', true))
            ->orderBy('p.nombre')->pluck('p.nombre', 'p.id')->all();
    }

    public static function tiposConPlantilla(): array
    {
        return DB::table('notif.tipos as t')->whereExists(fn ($q) => $q->from('notif.plantillas as p')
            ->whereColumn('p.tipo_codigo', 't.codigo')->whereNull('p.rol_codigo')->whereNotNull('p.version_publicada_id'))
            ->where('t.activo', true)->orderBy('t.nombre')->pluck('t.nombre', 't.codigo')->all();
    }
}
