<?php

namespace App\Filament\Pages;

use App\Dominio\DatosInvalidos;
use App\Dominio\Permisos\ServicioMatriz;
use App\Filament\Concerns\Servicio;
use App\Filament\Opciones;
use App\Models\Permiso;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * Matriz rol × permiso (CA-P07). Verla exige panel.permisos; cambiarla, además panel.roles.admin (RN-10.3).
 * La columna ADMIN no se edita: conserva todos los permisos.
 */
class MatrizPermisos extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.matriz-permisos';

    protected static ?string $title = 'Roles y permisos';

    protected static ?string $slug = 'roles-y-permisos';

    protected static string|UnitEnum|null $navigationGroup = 'Personas y permisos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return auth()->user()?->puede('panel.permisos') ?? false;
    }

    public function puedeEditar(): bool
    {
        $u = auth()->user();

        return $u?->persona_id !== null && app(ServicioMatriz::class)->puedeEditar((int) $u->persona_id);
    }

    public function table(Table $table): Table
    {
        $concedidos = DB::table('iam.rol_permisos')->get()->map(fn ($r) => "{$r->rol}|{$r->permiso}")->flip();
        $editable = $this->puedeEditar();

        $columnas = [
            TextColumn::make('codigo')->label('Permiso')->searchable()->fontFamily('mono')->wrap(),
            TextColumn::make('descripcion')->label('Descripción')->wrap()->toggleable(),
        ];
        foreach (Opciones::roles() as $rol => $nombre) {
            $columnas[] = ToggleColumn::make("rol_{$rol}")->label($nombre)
                ->getStateUsing(fn (Permiso $record) => $rol === 'ADMIN' || $concedidos->has("{$rol}|{$record->codigo}"))
                ->disabled(! $editable || $rol === 'ADMIN')
                ->authorize(fn () => $this->puedeEditar() && $rol !== 'ADMIN')
                ->updateStateUsing(function (Permiso $record, bool $state) use ($rol) {
                    try {
                        app(ServicioMatriz::class)->cambiar($rol, $record->codigo, $state, Servicio::actor(), Servicio::ip());
                        Notification::make()->success()->title(($state ? 'Concedido' : 'Quitado')." «{$record->codigo}» a {$rol}")->send();
                    } catch (DatosInvalidos $e) {
                        Notification::make()->danger()->title('No se cambió')->body($e->getMessage())->send();

                        return ! $state;
                    }

                    return $state;
                });
        }

        return $table
            ->query(Permiso::query())
            ->columns($columnas)
            ->defaultGroup(Group::make('modulo')->label('Módulo')->collapsible())
            ->defaultSort('codigo')
            ->paginated(false);
    }
}
