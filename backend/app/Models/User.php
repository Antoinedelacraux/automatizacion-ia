<?php

namespace App\Models;

use App\Dominio\Permisos\EvaluadorPermisos;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Usuario del panel (tabla panel.users). Los permisos no viven aquí: salen de la persona vinculada en iam.*.
 */
// persona_id y activo no son asignables en masa: se fijan de forma explícita (evita autoactivarse desde un formulario).
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'ultimo_acceso_en' => 'datetime',
            'password' => 'hashed',
            'activo' => 'boolean',
            'persona_id' => 'integer',
        ];
    }

    /** Solo usuarios activos, vinculados a una persona activa con el permiso panel.acceso. */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->activo
            && $this->persona_id !== null
            && app(EvaluadorPermisos::class)->puede($this->persona_id, 'panel.acceso');
    }

    public function puede(string $permiso, ?int $fundoId = null): bool
    {
        return $this->activo && $this->persona_id !== null
            && app(EvaluadorPermisos::class)->puede($this->persona_id, $permiso, $fundoId);
    }
}
