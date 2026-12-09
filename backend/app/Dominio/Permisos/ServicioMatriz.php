<?php

namespace App\Dominio\Permisos;

use App\Dominio\Auditoria\Auditor;
use App\Dominio\DatosInvalidos;
use Illuminate\Support\Facades\DB;

/**
 * Matriz rol × permiso (iam.rol_permisos). Editarla exige panel.permisos y panel.roles.admin (RN-10.3). El rol ADMIN
 * conserva siempre todos los permisos. Los cambios valen de inmediato para el bot y el panel (CA-P07): los permisos
 * se evalúan contra la BD en cada consulta, sin caché.
 */
class ServicioMatriz
{
    public function __construct(
        private readonly EvaluadorPermisos $permisos,
        private readonly Auditor $auditor,
    ) {}

    public function puedeEditar(int $actorId): bool
    {
        return $this->permisos->puede($actorId, 'panel.permisos') && $this->permisos->puede($actorId, 'panel.roles.admin');
    }

    public function cambiar(string $rol, string $permiso, bool $conceder, int $actorId, ?string $ip = null): void
    {
        if (! $this->puedeEditar($actorId)) {
            throw DatosInvalidos::en('', 'Editar la matriz de permisos requiere «panel.permisos» y «panel.roles.admin».');
        }
        if ($rol === 'ADMIN') {
            throw DatosInvalidos::en('', 'El rol ADMIN conserva siempre todos los permisos.');
        }
        if (! DB::table('iam.roles')->where('codigo', $rol)->exists() || ! DB::table('iam.permisos')->where('codigo', $permiso)->exists()) {
            throw DatosInvalidos::en('', 'Rol o permiso desconocido.');
        }

        DB::transaction(function () use ($rol, $permiso, $conceder, $actorId, $ip) {
            $tenia = DB::table('iam.rol_permisos')->where('rol', $rol)->where('permiso', $permiso)->lockForUpdate()->exists();
            if ($tenia === $conceder) {
                return;
            }
            if ($conceder) {
                DB::table('iam.rol_permisos')->insert(['rol' => $rol, 'permiso' => $permiso]);
            } else {
                DB::table('iam.rol_permisos')->where('rol', $rol)->where('permiso', $permiso)->delete();
            }
            $this->auditor->registrar($conceder ? 'rol_permiso.conceder' : 'rol_permiso.quitar', 'iam.rol_permisos',
                "{$rol}:{$permiso}", ['concedido' => $tenia], ['concedido' => $conceder], $actorId, 'panel', $ip);
        });
    }

    /**
     * Permisos efectivos de una persona: por cada permiso, si lo tiene en todos los fundos, en cuáles, o no.
     *
     * @return list<array{permiso:string, descripcion:string, alcance:string}>
     */
    public function efectivos(int $personaId): array
    {
        $fundos = DB::table('transporte.fundos')->where('activo', true)->orderBy('codigo')->pluck('codigo', 'id');
        $filas = [];
        foreach (DB::table('iam.permisos')->orderBy('modulo')->orderBy('codigo')->get() as $p) {
            if ($this->permisos->puede($personaId, $p->codigo)) {
                $alcance = $p->por_fundo ? 'Todos los fundos' : 'Sí';
            } elseif ($p->por_fundo) {
                $en = $fundos->filter(fn ($c, $id) => $this->permisos->puede($personaId, $p->codigo, (int) $id))->values()->all();
                $alcance = $en === [] ? '' : implode(', ', $en);
            } else {
                $alcance = '';
            }
            if ($alcance !== '') {
                $filas[] = ['permiso' => $p->codigo, 'descripcion' => $p->descripcion, 'alcance' => $alcance];
            }
        }

        return $filas;
    }
}
