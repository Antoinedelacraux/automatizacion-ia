<?php

namespace App\Console\Commands;

use App\Dominio\Auditoria\Auditor;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Crea un usuario del panel vinculado a una persona. Lo ejecuta una persona en la terminal (la contraseña se
 * escribe de forma oculta y nunca se registra). Si no existe ningún administrador, ofrece asignar el rol ADMIN
 * (arranque inicial); después, los roles se asignan desde el panel con las reglas RN-10.
 *
 * Uso: docker compose ... exec app php artisan panel:crear-usuario
 */
class CrearUsuarioPanel extends Command
{
    protected $signature = 'panel:crear-usuario';

    protected $description = 'Crea un usuario del panel vinculado a una persona (contraseña oculta)';

    public function handle(Auditor $auditor): int
    {
        $nombre = text('Nombre de la persona', required: true, validate: fn ($v) => mb_strlen(trim($v)) < 3 ? 'Mínimo 3 caracteres' : null);
        $email = text('Correo para iniciar sesión', required: true, validate: function ($v) {
            if (! filter_var($v, FILTER_VALIDATE_EMAIL)) {
                return 'Correo no válido';
            }

            return User::where('email', mb_strtolower($v))->exists() ? 'Ya existe un usuario con ese correo' : null;
        });
        $clave = password('Contraseña (mínimo 12 caracteres)', required: true,
            validate: fn ($v) => mb_strlen($v) < 12 ? 'Mínimo 12 caracteres' : null);
        $repetida = password('Repite la contraseña', required: true);
        if (! hash_equals($clave, $repetida)) {
            $this->error('Las contraseñas no coinciden. No se creó nada.');

            return self::FAILURE;
        }

        $hayAdmin = DB::table('iam.persona_roles as pr')
            ->join('iam.personas as p', 'p.id', '=', 'pr.persona_id')
            ->where('pr.rol', 'ADMIN')->where('p.activo', true)->exists();
        $hacerAdmin = ! $hayAdmin && confirm('No hay ningún administrador. ¿Asignar el rol ADMIN a esta persona?', default: true);

        $usuario = DB::transaction(function () use ($nombre, $email, $clave, $hacerAdmin, $auditor) {
            $personaId = (int) DB::table('iam.personas')->insertGetId(['nombre' => trim($nombre)]);
            if ($hacerAdmin) {
                DB::table('iam.persona_roles')->insert(['persona_id' => $personaId, 'rol' => 'ADMIN']);
            }
            $usuario = new User(['name' => trim($nombre), 'email' => mb_strtolower($email), 'password' => $clave]);
            $usuario->persona_id = $personaId;
            $usuario->activo = true;
            $usuario->save();
            $auditor->registrar('usuario_panel.crear', 'panel.users', (string) $usuario->id, null,
                ['email' => $usuario->email, 'persona_id' => $personaId, 'rol_admin' => $hacerAdmin], null, 'sistema');

            return $usuario;
        });

        $this->info("Usuario {$usuario->email} creado (persona {$usuario->persona_id})".($hacerAdmin ? ' con rol ADMIN.' : '.'));
        if (! $hacerAdmin) {
            $this->warn('Sin roles todavía: un administrador debe asignarle permisos (panel.acceso) desde el panel.');
        }

        return self::SUCCESS;
    }
}
