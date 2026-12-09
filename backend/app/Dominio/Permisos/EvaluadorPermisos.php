<?php

namespace App\Dominio\Permisos;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Permisos efectivos (ADR-005, CA-K02): denegar explícito > permitir explícito > rol.
 *
 * Alcance por fundo: si el permiso admite fundo (iam.permisos.por_fundo) y se pregunta por un fundo, aplican las
 * reglas de "todos los fundos" (fundo_id NULL) y las de ese fundo. Si no se indica fundo, solo las de todos.
 * Si el permiso no admite fundo, el fundo se ignora.
 */
class EvaluadorPermisos
{
    public function puede(int $personaId, string $permiso, ?int $fundoId = null): bool
    {
        $activa = DB::table('iam.personas')->where('id', $personaId)->value('activo');
        if ($activa !== true) {
            return false;
        }

        $porFundo = DB::table('iam.permisos')->where('codigo', $permiso)->value('por_fundo');
        if ($porFundo === null) {
            return false;   // permiso desconocido: nunca se concede
        }

        $alcance = function (Builder $q, string $columna) use ($porFundo, $fundoId): void {
            if (! $porFundo) {
                return;
            }
            $q->where(function (Builder $w) use ($columna, $fundoId) {
                $w->whereNull($columna);
                if ($fundoId !== null) {
                    $w->orWhere($columna, $fundoId);
                }
            });
        };

        $explicitas = DB::table('iam.persona_permisos as pp')
            ->where('pp.persona_id', $personaId)
            ->where('pp.permiso', $permiso)
            ->tap(fn (Builder $q) => $alcance($q, 'pp.fundo_id'))
            ->pluck('pp.efecto');

        if ($explicitas->contains('denegar')) {
            return false;
        }
        if ($explicitas->contains('permitir')) {
            return true;
        }

        return DB::table('iam.persona_roles as pr')
            ->join('iam.rol_permisos as rp', 'rp.rol', '=', 'pr.rol')
            ->where('pr.persona_id', $personaId)
            ->where('rp.permiso', $permiso)
            ->where('pr.vigente_desde', '<=', DB::raw('current_date'))
            ->where(fn (Builder $w) => $w->whereNull('pr.vigente_hasta')->orWhere('pr.vigente_hasta', '>=', DB::raw('current_date')))
            ->tap(fn (Builder $q) => $alcance($q, 'pr.fundo_id'))
            ->exists();
    }
}
