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
}
