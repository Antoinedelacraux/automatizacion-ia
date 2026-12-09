<?php

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Autorización de un recurso del panel por un permiso de iam.* (CA-P02). El recurso declara
 * `protected static string $permiso`. Sin borrado: los registros se desactivan.
 */
trait ConPermiso
{
    private static function autorizado(): bool
    {
        $u = auth()->user();

        return $u !== null && $u->puede(static::$permiso);
    }

    public static function canViewAny(): bool
    {
        return self::autorizado();
    }

    public static function canView(Model $record): bool
    {
        return self::autorizado();
    }

    public static function canCreate(): bool
    {
        return self::autorizado();
    }

    public static function canEdit(Model $record): bool
    {
        return self::autorizado();
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }
}
