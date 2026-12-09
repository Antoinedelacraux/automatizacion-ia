<?php

namespace App\Dominio\Personas;

use App\Dominio\Auditoria\Auditor;
use App\Dominio\DatosInvalidos;
use App\Dominio\Permisos\EvaluadorPermisos;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Alta y edición de personas desde el panel en una sola operación (CA-P03): datos, números de WhatsApp, roles por
 * fundo, permisos especiales y suscripciones. Aplica las salvaguardas de RN-10 y queda auditado.
 *
 * Datos: nombre, activo, es_prueba, notas,
 *   numeros[]       {numero, es_destino, activo}
 *   roles[]         {rol, fundo_id|null, vigente_hasta|null}
 *   permisos[]      {permiso, fundo_id|null, efecto: permitir|denegar, motivo}
 *   suscripciones[] {tipo_codigo, fundo_id|null, activa}
 */
class ServicioPersonas
{
    /** Clave del bloqueo consultivo que serializa los cambios de personas (RN-10.4). */
    private const BLOQUEO_IAM = 7310401;

    public const ADMIN = 'ADMIN';

    public function __construct(
        private readonly EvaluadorPermisos $permisos,
        private readonly Auditor $auditor,
    ) {}

    /** Número de WhatsApp en E.164 sin «+» (CA-P04). Un celular peruano de 9 dígitos recibe el prefijo 51. */
    public static function normalizarNumero(string $numero): ?string
    {
        $limpio = trim($numero);
        if (! preg_match('/^\+?[\d\s\-().]+$/', $limpio)) {
            return null;
        }
        $digitos = preg_replace('/\D/', '', $limpio) ?? '';
        if (! str_starts_with($limpio, '+') && preg_match('/^9\d{8}$/', $digitos)) {
            $digitos = '51'.$digitos;
        }

        return preg_match('/^[1-9]\d{7,14}$/', $digitos) ? $digitos : null;
    }

    /** @return int id de la persona */
    public function guardar(?int $personaId, array $datos, int $actorId, ?string $ip = null): int
    {
        if (! $this->permisos->puede($actorId, 'panel.personas')) {
            throw DatosInvalidos::en('', 'No tienes permiso para gestionar personas.');
        }
        $d = $this->validar($datos, $personaId);

        try {
            return DB::transaction(fn () => $this->guardarEnTransaccion($personaId, $d, $actorId, $ip));
        } catch (UniqueConstraintViolationException) {
            throw DatosInvalidos::en('numeros', 'Otro usuario acaba de guardar un dato igual (p. ej. el mismo número). Revisa y vuelve a intentarlo.');
        }
    }

    private function guardarEnTransaccion(?int $personaId, array $d, int $actorId, ?string $ip): int
    {
        // Un cambio de personas a la vez: la regla «siempre un administrador activo» no admite carreras.
        DB::select('SELECT pg_advisory_xact_lock(?)', [self::BLOQUEO_IAM]);
        $antes = $personaId === null ? null : $this->instantanea($personaId, bloquear: true);
        if ($personaId !== null && $antes === null) {
            throw DatosInvalidos::en('', 'La persona no existe.');
        }
        $this->reglasDeAsignacion($personaId, $antes, $d, $actorId);

        if ($personaId === null) {
            $personaId = (int) DB::table('iam.personas')->insertGetId([
                'nombre' => $d['nombre'], 'activo' => $d['activo'], 'es_prueba' => $d['es_prueba'], 'notas' => $d['notas'],
            ]);
        } else {
            DB::table('iam.personas')->where('id', $personaId)->update([
                'nombre' => $d['nombre'], 'activo' => $d['activo'], 'es_prueba' => $d['es_prueba'], 'notas' => $d['notas'],
                'updated_at' => DB::raw('now()'),
            ]);
        }

        $this->sincronizarNumeros($personaId, $d['numeros']);
        $this->sincronizarRoles($personaId, $d['roles']);
        $this->sincronizarPermisos($personaId, $d['permisos']);
        $this->sincronizarSuscripciones($personaId, $d['suscripciones']);
        $this->exigirAdministrador();   // RN-10.4

        if ($antes !== null && $antes['activo'] && ! $d['activo']) {
            $this->alDesactivar($personaId);   // CA-P05
        }

        $despues = $this->instantanea($personaId);
        $this->auditor->registrar($antes === null ? 'persona.crear' : 'persona.editar', 'iam.personas', (string) $personaId,
            $antes, $despues, $actorId, 'panel', $ip);

        return $personaId;
    }

    /** Estado completo de una persona para el formulario y la auditoría. */
    public function instantanea(int $personaId, bool $bloquear = false): ?array
    {
        $q = DB::table('iam.personas')->where('id', $personaId);
        $p = ($bloquear ? $q->lockForUpdate() : $q)->first();
        if ($p === null) {
            return null;
        }

        return [
            'nombre' => $p->nombre, 'activo' => (bool) $p->activo, 'es_prueba' => (bool) $p->es_prueba, 'notas' => $p->notas,
            'numeros' => DB::table('iam.identidades')->where('persona_id', $personaId)->where('canal', 'whatsapp')
                ->where('tipo', 'phone')->where('activo', true)->orderBy('id')
                ->get(['identificador as numero', 'es_destino'])
                ->map(fn ($n) => ['numero' => $n->numero, 'es_destino' => (bool) $n->es_destino, 'activo' => true])->all(),
            'roles' => DB::table('iam.persona_roles')->where('persona_id', $personaId)->orderBy('id')
                ->get(['rol', 'fundo_id', 'vigente_hasta'])
                ->map(fn ($r) => ['rol' => $r->rol, 'fundo_id' => $r->fundo_id === null ? null : (int) $r->fundo_id,
                    'vigente_hasta' => $r->vigente_hasta])->all(),
            'permisos' => DB::table('iam.persona_permisos')->where('persona_id', $personaId)->orderBy('id')
                ->get(['permiso', 'fundo_id', 'efecto', 'motivo'])
                ->map(fn ($r) => ['permiso' => $r->permiso, 'fundo_id' => $r->fundo_id === null ? null : (int) $r->fundo_id,
                    'efecto' => $r->efecto, 'motivo' => $r->motivo])->all(),
            'suscripciones' => DB::table('notif.suscripciones')->where('persona_id', $personaId)->where('activa', true)
                ->orderBy('id')->get(['tipo_codigo', 'fundo_id'])
                ->map(fn ($s) => ['tipo_codigo' => $s->tipo_codigo, 'fundo_id' => $s->fundo_id === null ? null : (int) $s->fundo_id,
                    'activa' => true])->all(),
        ];
    }

    /** Suscripciones sugeridas para los roles dados (notif.suscripciones_rol); no se aplican solas. */
    public function suscripcionesSugeridas(array $roles): array
    {
        $sugeridas = [];
        foreach ($roles as $r) {
            if (empty($r['rol'])) {
                continue;
            }
            foreach (DB::table('notif.suscripciones_rol')->where('rol', $r['rol'])->pluck('tipo_codigo') as $tipo) {
                $sugeridas[$tipo.'|'.($r['fundo_id'] ?? '')] = ['tipo_codigo' => $tipo, 'fundo_id' => $r['fundo_id'] ?? null, 'activa' => true];
            }
        }

        return array_values($sugeridas);
    }

    /**
     * Actividad de una persona (CA-P09): mensajes recibidos y enviados, cambios en viajes y cambios de configuración.
     *
     * @return array{recibidos:list<array>, enviados:list<array>, viajes:list<array>, cambios:list<array>}
     */
    public function actividad(int $personaId, int $limite = 20): array
    {
        $fecha = fn ($t) => $t === null ? null : CarbonImmutable::parse($t)->setTimezone('America/Lima')->format('d/m/Y H:i');

        return [
            'recibidos' => DB::table('core.inbound_messages')->where('persona_id', $personaId)->orderByDesc('id')->limit($limite)
                ->get(['recibido_en', 'tipo', 'texto', 'estado', 'intencion'])
                ->map(fn ($m) => ['fecha' => $fecha($m->recibido_en), 'tipo' => $m->tipo, 'estado' => $m->estado,
                    'intencion' => $m->intencion, 'texto' => mb_substr((string) $m->texto, 0, 160)])->all(),
            'enviados' => DB::table('notif.mensajes_salida')->where('persona_id', $personaId)->orderByDesc('id')->limit($limite)
                ->get(['created_at', 'tipo_codigo', 'estado'])
                ->map(fn ($m) => ['fecha' => $fecha($m->created_at), 'tipo' => $m->tipo_codigo, 'estado' => $m->estado])->all(),
            'viajes' => DB::table('transporte.viaje_historial as h')->join('transporte.viajes as v', 'v.id', '=', 'h.viaje_id')
                ->where('h.actor_id', $personaId)->orderByDesc('h.id')->limit($limite)
                ->get(['h.created_at', 'v.codigo', 'h.accion', 'h.campo', 'h.canal'])
                ->map(fn ($h) => ['fecha' => $fecha($h->created_at), 'codigo' => $h->codigo, 'accion' => $h->accion,
                    'campo' => $h->campo, 'canal' => $h->canal])->all(),
            'cambios' => DB::table('core.audit_log')
                ->where(fn ($q) => $q->where('actor_id', $personaId)
                    ->orWhere(fn ($q2) => $q2->where('entidad', 'iam.personas')->where('entidad_id', (string) $personaId)))
                ->orderByDesc('id')->limit($limite)
                ->get(['created_at', 'accion', 'entidad', 'entidad_id', 'actor_id'])
                ->map(fn ($a) => ['fecha' => $fecha($a->created_at), 'accion' => $a->accion, 'entidad' => $a->entidad,
                    'entidad_id' => $a->entidad_id, 'propio' => (int) $a->actor_id === $personaId])->all(),
        ];
    }

    // ------------------------------------------------------------------ validación

    private function validar(array $d, ?int $personaId): array
    {
        $errores = [];
        $nombre = preg_replace('/\s+/u', ' ', trim((string) ($d['nombre'] ?? ''))) ?? '';
        if (mb_strlen($nombre) < 3 || mb_strlen($nombre) > 120) {
            $errores['nombre'] = 'El nombre debe tener entre 3 y 120 caracteres.';
        }

        $numeros = [];
        foreach ($d['numeros'] ?? [] as $n) {
            $original = trim((string) ($n['numero'] ?? ''));
            if ($original === '') {
                continue;
            }
            $numero = self::normalizarNumero($original);
            if ($numero === null) {
                $errores['numeros'] = "El número «{$original}» no es válido: usa el formato internacional, p. ej. +51 900 000 001.";
                continue;
            }
            if (isset($numeros[$numero])) {
                $errores['numeros'] = "El número {$numero} está repetido.";
                continue;
            }
            $otro = DB::table('iam.identidades')->where('canal', 'whatsapp')->where('tipo', 'phone')
                ->where('identificador', $numero)->when($personaId !== null, fn ($q) => $q->where('persona_id', '<>', $personaId))
                ->exists();
            if ($otro) {
                $errores['numeros'] = "El número {$numero} ya pertenece a otra persona.";
                continue;
            }
            $numeros[$numero] = ['numero' => $numero, 'es_destino' => (bool) ($n['es_destino'] ?? true)];
        }

        $fundos = DB::table('transporte.fundos')->pluck('activo', 'id')->all();
        $fundoValido = fn ($f) => $f === null || array_key_exists((int) $f, $fundos);
        $hoy = CarbonImmutable::now('America/Lima')->toDateString();

        $roles = [];
        $rolesValidos = DB::table('iam.roles')->pluck('codigo')->all();
        $rolesGuardados = $personaId === null ? [] : DB::table('iam.persona_roles')->where('persona_id', $personaId)
            ->get(['rol', 'fundo_id', 'vigente_hasta'])
            ->map(fn ($r) => $r->rol.'|'.$r->fundo_id.'|'.($r->vigente_hasta === null ? '' : substr((string) $r->vigente_hasta, 0, 10)))->all();
        foreach ($d['roles'] ?? [] as $r) {
            $rol = (string) ($r['rol'] ?? '');
            $fundo = self::fundo($r['fundo_id'] ?? null);
            if (! in_array($rol, $rolesValidos, true) || ! $fundoValido($fundo)) {
                $errores['roles'] = 'Hay un rol o un fundo que no existe.';
                continue;
            }
            $hasta = empty($r['vigente_hasta']) ? null : (string) $r['vigente_hasta'];
            if ($hasta !== null && (! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $hasta, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                $errores['roles'] = "La fecha de vigencia del rol {$rol} no es válida.";
                continue;
            }
            $hasta = $hasta === null ? null : substr($hasta, 0, 10);
            if ($hasta !== null && $hasta < $hoy && ! in_array("{$rol}|{$fundo}|{$hasta}", $rolesGuardados, true)) {
                $errores['roles'] = "La vigencia del rol {$rol} ya terminó.";
            }
            $clave = $rol.'|'.$fundo;
            if (isset($roles[$clave])) {
                $errores['roles'] = "El rol {$rol} está repetido para el mismo alcance.";
            }
            $roles[$clave] = ['rol' => $rol, 'fundo_id' => $fundo, 'vigente_hasta' => $hasta];
        }

        $permisos = [];
        $catalogo = DB::table('iam.permisos')->pluck('por_fundo', 'codigo')->all();
        foreach ($d['permisos'] ?? [] as $p) {
            $permiso = (string) ($p['permiso'] ?? '');
            $fundo = self::fundo($p['fundo_id'] ?? null);
            $efecto = $p['efecto'] ?? '';
            $motivo = trim((string) ($p['motivo'] ?? ''));
            if (! array_key_exists($permiso, $catalogo) || ! $fundoValido($fundo) || ! in_array($efecto, ['permitir', 'denegar'], true)) {
                $errores['permisos'] = 'Hay un permiso, un fundo o un efecto que no existe.';
                continue;
            }
            if ($fundo !== null && ! $catalogo[$permiso]) {
                $errores['permisos'] = "El permiso {$permiso} no admite alcance por fundo.";
            }
            if (mb_strlen($motivo) < 5) {
                $errores['permisos'] = 'Cada permiso especial necesita un motivo (mínimo 5 caracteres).';
            }
            $clave = $permiso.'|'.$fundo;
            if (isset($permisos[$clave])) {
                $errores['permisos'] = "El permiso {$permiso} está repetido para el mismo alcance.";
            }
            $permisos[$clave] = ['permiso' => $permiso, 'fundo_id' => $fundo, 'efecto' => $efecto, 'motivo' => mb_substr($motivo, 0, 500)];
        }

        $suscripciones = [];
        $tipos = DB::table('notif.tipos')->where('admite_suscripcion', true)->where('activo', true)->pluck('permiso_requerido', 'codigo')->all();
        foreach ($d['suscripciones'] ?? [] as $s) {
            if (array_key_exists('activa', $s) && ! $s['activa']) {
                continue;
            }
            $tipo = (string) ($s['tipo_codigo'] ?? '');
            $fundo = self::fundo($s['fundo_id'] ?? null);
            if (! array_key_exists($tipo, $tipos) || ! $fundoValido($fundo)) {
                $errores['suscripciones'] = 'Hay una notificación o un fundo que no existe o no admite suscripción.';
                continue;
            }
            $suscripciones[$tipo.'|'.$fundo] = ['tipo_codigo' => $tipo, 'fundo_id' => $fundo, 'permiso' => $tipos[$tipo]];
        }

        if ($errores !== []) {
            throw new DatosInvalidos($errores);
        }

        return [
            'nombre' => $nombre, 'activo' => (bool) ($d['activo'] ?? true), 'es_prueba' => (bool) ($d['es_prueba'] ?? false),
            'notas' => ($n = trim((string) ($d['notas'] ?? ''))) === '' ? null : mb_substr($n, 0, 2000),
            'numeros' => array_values($numeros), 'roles' => array_values($roles),
            'permisos' => array_values($permisos), 'suscripciones' => array_values($suscripciones),
        ];
    }

    private static function fundo(mixed $f): ?int
    {
        return $f === null || $f === '' ? null : (int) $f;
    }

    // ------------------------------------------------------------------ RN-10

    private function reglasDeAsignacion(?int $personaId, ?array $antes, array $d, int $actorId): void
    {
        $clavesRol = fn (array $rs) => array_map(fn ($r) => $r['rol'].'|'.$r['fundo_id'].'|'.$r['vigente_hasta'], $rs);
        $clavesPermiso = fn (array $ps) => array_map(fn ($p) => $p['permiso'].'|'.$p['fundo_id'].'|'.$p['efecto'], $ps);
        $alertas = fn (array $ss) => array_map(fn ($s) => $s['fundo_id'],
            array_values(array_filter($ss, fn ($s) => $s['tipo_codigo'] === 'sistema.alerta')));

        $rolesAntes = $antes['roles'] ?? [];
        $permisosAntes = $antes['permisos'] ?? [];
        $rolesCambiados = $this->diferencia($rolesAntes, $d['roles'], $clavesRol);
        $permisosCambiados = $this->diferencia($permisosAntes, $d['permisos'], $clavesPermiso);

        // RN-10.1: nadie modifica sus propios roles, permisos ni suscripciones a alertas operativas
        if ($personaId === $actorId) {
            $alertasAntes = $alertas($antes['suscripciones'] ?? []);
            $alertasDespues = $alertas($d['suscripciones']);
            sort($alertasAntes);
            sort($alertasDespues);
            if ($rolesCambiados !== [] || $permisosCambiados !== [] || $alertasAntes !== $alertasDespues) {
                throw DatosInvalidos::en('', 'No puedes modificar tus propios roles, permisos ni alertas operativas.');
            }
            if (! $d['activo']) {
                throw DatosInvalidos::en('activo', 'No puedes desactivarte a ti mismo.');
            }
        }

        $superAdmin = $this->permisos->puede($actorId, 'panel.roles.admin');
        if ($superAdmin) {
            return;
        }

        // Personas de prueba: en modo allowlist reciben WhatsApp real, así que marcarlas es decisión de un superadministrador.
        if ($d['es_prueba'] !== (bool) ($antes['es_prueba'] ?? false)) {
            throw DatosInvalidos::en('es_prueba', 'Marcar o desmarcar a una persona de prueba requiere el permiso «panel.roles.admin».');
        }

        // Quien tiene algo que el actor no tiene (o es ADMIN) solo puede cambiar su nombre y notas: sus números,
        // notificaciones, permisos, estado y roles quedan para un superadministrador (RN-10.2 y 10.3; evita que alguien
        // ponga su propio número a un administrador, lo deje sin acceso con «denegar» o lo desactive).
        if ($antes !== null && $personaId !== $actorId && $this->esSuperior($antes, $actorId)) {
            $sinCambios = fn (array $x) => [$x['activo'], $x['numeros'], $x['roles'], $x['permisos'], $x['suscripciones']];
            $normalizar = fn (array $x) => [
                (bool) $x['activo'],
                collect($x['numeros'])->map(fn ($n) => $n['numero'].'|'.(int) $n['es_destino'])->sort()->values()->all(),
                collect($x['roles'])->map(fn ($r) => $r['rol'].'|'.$r['fundo_id'].'|'.substr((string) $r['vigente_hasta'], 0, 10))->sort()->values()->all(),
                collect($x['permisos'])->map(fn ($p) => $p['permiso'].'|'.$p['fundo_id'].'|'.$p['efecto'])->sort()->values()->all(),
                collect($x['suscripciones'])->filter(fn ($s) => $s['activa'] ?? true)
                    ->map(fn ($s) => $s['tipo_codigo'].'|'.$s['fundo_id'])->sort()->values()->all(),
            ];
            if ($normalizar($antes) !== $normalizar($d)) {
                throw DatosInvalidos::en('', 'Esta persona tiene permisos que tú no tienes: solo puedes cambiar su nombre y notas. '
                    .'Lo demás requiere el permiso «panel.roles.admin».');
            }
        }

        // RN-10.3: el rol ADMIN (asignarlo, quitarlo o desactivar a quien lo tiene) exige panel.roles.admin
        $tieneAdmin = collect($rolesAntes)->contains('rol', self::ADMIN);
        if (collect($rolesCambiados)->contains('rol', self::ADMIN) || ($tieneAdmin && $antes['activo'] && ! $d['activo'])) {
            throw DatosInvalidos::en('roles', 'Asignar, quitar o desactivar el rol ADMIN requiere el permiso «panel.roles.admin».');
        }

        // RN-10.2: solo se concede (o se quita) lo que uno mismo tiene, y dentro de sus fundos
        foreach ($rolesCambiados as $r) {
            foreach (DB::table('iam.rol_permisos')->where('rol', $r['rol'])->pluck('permiso') as $p) {
                if (! $this->permisos->puede($actorId, $p, $r['fundo_id'])) {
                    throw DatosInvalidos::en('roles', "No puedes asignar ni quitar el rol {$r['rol']}"
                        .($r['fundo_id'] === null ? ' en todos los fundos' : ' en ese fundo').": no tienes el permiso «{$p}».");
                }
            }
        }
        foreach ($permisosCambiados as $p) {
            if (! $this->permisos->puede($actorId, $p['permiso'], $p['fundo_id'])) {
                throw DatosInvalidos::en('permisos', "No puedes conceder ni quitar «{$p['permiso']}»: no lo tienes"
                    .($p['fundo_id'] === null ? ' en todos los fundos.' : ' en ese fundo.'));
            }
        }
    }

    /** Elementos que están en un solo lado (agregados o quitados). */
    private function diferencia(array $antes, array $despues, \Closure $clave): array
    {
        $a = array_combine($clave($antes), $antes) ?: [];
        $b = array_combine($clave($despues), $despues) ?: [];

        return array_values(array_diff_key($a, $b) + array_diff_key($b, $a));
    }

    /** ¿La persona (según sus filas guardadas) tiene el rol ADMIN o algo que el actor no puede conceder? */
    private function esSuperior(array $antes, int $actorId): bool
    {
        foreach ($antes['roles'] as $r) {
            if ($r['rol'] === self::ADMIN) {
                return true;
            }
            foreach (DB::table('iam.rol_permisos')->where('rol', $r['rol'])->pluck('permiso') as $p) {
                if (! $this->permisos->puede($actorId, $p, $r['fundo_id'])) {
                    return true;
                }
            }
        }
        foreach ($antes['permisos'] as $p) {
            if ($p['efecto'] === 'permitir' && ! $this->permisos->puede($actorId, $p['permiso'], $p['fundo_id'])) {
                return true;
            }
        }

        return false;
    }

    /** RN-10.4: debe quedar una persona activa que pueda entrar al panel y administrar personas y roles. */
    private function exigirAdministrador(): void
    {
        $candidatas = DB::table('iam.persona_roles')->where('rol', self::ADMIN)->pluck('persona_id')
            ->merge(DB::table('iam.persona_permisos')->where('permiso', 'panel.roles.admin')->where('efecto', 'permitir')->pluck('persona_id'))
            ->unique();
        $hay = $candidatas->contains(fn ($id) => $this->permisos->puede((int) $id, 'panel.acceso')
            && $this->permisos->puede((int) $id, 'panel.personas') && $this->permisos->puede((int) $id, 'panel.roles.admin'));
        if (! $hay) {
            throw DatosInvalidos::en('roles', 'Debe quedar al menos un administrador activo.');
        }
    }

    // ------------------------------------------------------------------ sincronización

    private function sincronizarNumeros(int $personaId, array $numeros): void
    {
        $existentes = DB::table('iam.identidades')->where('persona_id', $personaId)->where('canal', 'whatsapp')
            ->where('tipo', 'phone')->get()->keyBy('identificador');
        $vigentes = array_column($numeros, 'numero');
        foreach ($existentes as $numero => $fila) {
            if (! in_array($numero, $vigentes, true) && $fila->activo) {
                DB::table('iam.identidades')->where('id', $fila->id)->update(['activo' => false]);   // baja lógica
            }
        }
        foreach ($numeros as $n) {
            if (isset($existentes[$n['numero']])) {
                DB::table('iam.identidades')->where('id', $existentes[$n['numero']]->id)
                    ->update(['activo' => true, 'es_destino' => $n['es_destino']]);
            } else {
                DB::table('iam.identidades')->insert(['persona_id' => $personaId, 'canal' => 'whatsapp', 'tipo' => 'phone',
                    'identificador' => $n['numero'], 'es_destino' => $n['es_destino']]);
            }
        }
    }

    private function sincronizarRoles(int $personaId, array $roles): void
    {
        $existentes = DB::table('iam.persona_roles')->where('persona_id', $personaId)->get();
        $claves = array_map(fn ($r) => $r['rol'].'|'.$r['fundo_id'], $roles);
        foreach ($existentes as $e) {
            if (! in_array($e->rol.'|'.$e->fundo_id, $claves, true)) {
                DB::table('iam.persona_roles')->where('id', $e->id)->delete();
            }
        }
        foreach ($roles as $r) {
            DB::table('iam.persona_roles')->upsert(
                [['persona_id' => $personaId, 'rol' => $r['rol'], 'fundo_id' => $r['fundo_id'], 'vigente_hasta' => $r['vigente_hasta']]],
                ['persona_id', 'rol', 'fundo_id'], ['vigente_hasta']);
        }
    }

    private function sincronizarPermisos(int $personaId, array $permisos): void
    {
        $existentes = DB::table('iam.persona_permisos')->where('persona_id', $personaId)->get();
        $claves = array_map(fn ($p) => $p['permiso'].'|'.$p['fundo_id'], $permisos);
        foreach ($existentes as $e) {
            if (! in_array($e->permiso.'|'.$e->fundo_id, $claves, true)) {
                DB::table('iam.persona_permisos')->where('id', $e->id)->delete();
            }
        }
        foreach ($permisos as $p) {
            DB::table('iam.persona_permisos')->upsert(
                [['persona_id' => $personaId, 'permiso' => $p['permiso'], 'fundo_id' => $p['fundo_id'], 'efecto' => $p['efecto'], 'motivo' => $p['motivo']]],
                ['persona_id', 'permiso', 'fundo_id'], ['efecto', 'motivo']);
        }
    }

    /** Se valida después de guardar roles y permisos: solo tipos y fundos con permiso notif.* (notificaciones.md §2). */
    private function sincronizarSuscripciones(int $personaId, array $suscripciones): void
    {
        $fundos = DB::table('transporte.fundos')->where('activo', true)->pluck('id')->all();
        foreach ($suscripciones as $s) {
            $permitido = $s['permiso'] === null
                || ($s['fundo_id'] !== null
                    ? $this->permisos->puede($personaId, $s['permiso'], $s['fundo_id'])
                    : ($this->permisos->puede($personaId, $s['permiso'])
                        || collect($fundos)->contains(fn ($f) => $this->permisos->puede($personaId, $s['permiso'], (int) $f))));
            if (! $permitido) {
                throw DatosInvalidos::en('suscripciones', "La persona no tiene el permiso «{$s['permiso']}»"
                    .($s['fundo_id'] === null ? '' : ' en ese fundo').' para recibir esa notificación.');
            }
        }

        $claves = array_map(fn ($s) => $s['tipo_codigo'].'|'.$s['fundo_id'], $suscripciones);
        foreach (DB::table('notif.suscripciones')->where('persona_id', $personaId)->get() as $e) {
            if ($e->activa && ! in_array($e->tipo_codigo.'|'.$e->fundo_id, $claves, true)) {
                DB::table('notif.suscripciones')->where('id', $e->id)->update(['activa' => false, 'updated_at' => DB::raw('now()')]);
            }
        }
        foreach ($suscripciones as $s) {
            DB::table('notif.suscripciones')->upsert(
                [['persona_id' => $personaId, 'tipo_codigo' => $s['tipo_codigo'], 'fundo_id' => $s['fundo_id'], 'activa' => true]],
                ['persona_id', 'tipo_codigo', 'fundo_id'], ['activa']);
        }
    }

    /** CA-P05: sin envíos pendientes ni conversaciones abiertas. El acceso al bot y al panel ya exige persona activa. */
    private function alDesactivar(int $personaId): void
    {
        DB::table('notif.mensajes_salida')->where('persona_id', $personaId)->whereIn('estado', ['pendiente', 'reintentar'])
            ->update(['estado' => 'cancelado', 'ultimo_error' => 'Persona desactivada']);
        DB::table('core.conversaciones')->where('persona_id', $personaId)->where('estado', 'abierta')
            ->update(['estado' => 'cancelada']);
    }
}
