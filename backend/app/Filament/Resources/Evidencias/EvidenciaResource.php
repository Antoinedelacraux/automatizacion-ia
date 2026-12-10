<?php

namespace App\Filament\Resources\Evidencias;

use App\Dominio\DatosInvalidos;
use App\Dominio\Llegadas\ServicioLlegadas;
use App\Filament\Resources\Evidencias\Pages\ListarEvidencias;
use App\Models\Evidencia;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Fotos sin asignar y tardías (RN-5.5, RN-5.6; M7 de la revisión 3.7): la bandeja a la que apunta la alerta
 * «Foto de llegada sin viaje». Requiere `evidencia.asignar` con alcance global, porque una foto sin viaje no tiene
 * fundo. Desde aquí se ven y se descartan; una tardía se usa desde «Regularizar llegada» en la ficha del viaje.
 */
class EvidenciaResource extends Resource
{
    protected static ?string $model = Evidencia::class;

    protected static ?string $slug = 'fotos-sin-asignar';

    protected static ?string $modelLabel = 'foto sin asignar';

    protected static ?string $pluralModelLabel = 'fotos sin asignar';

    protected static ?string $navigationLabel = 'Fotos sin asignar';

    protected static string|UnitEnum|null $navigationGroup = 'Operación';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        $u = auth()->user();

        return $u !== null && $u->puede('panel.acceso') && $u->puede('evidencia.asignar');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('estado', ['sin_asignar', 'tardia'])->with('persona');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('recibida_en')->label('Recibida')->dateTime('d/m/Y H:i', 'America/Lima')->sortable(),
                TextColumn::make('estado')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'tardia' ? 'Tardía' : 'Sin asignar')
                    ->color(fn (string $state) => $state === 'tardia' ? 'warning' : 'gray'),
                TextColumn::make('persona.nombre')->label('Enviada por')->searchable(),
                TextColumn::make('nota')->label('Nota')->placeholder('—')->wrap(),
                TextColumn::make('ver')->label('Foto')
                    ->state(fn ($record) => $record->archivo_purgado_en === null ? 'Ver foto' : 'Eliminada (retención)')
                    ->color(fn ($record) => $record->archivo_purgado_en === null ? 'primary' : 'gray')
                    ->url(fn ($record) => $record->archivo_purgado_en === null
                        ? route('evidencia.ver', ['evidencia' => $record->id]) : null, shouldOpenInNewTab: true),
            ])
            ->defaultSort('recibida_en', 'desc')
            ->filters([
                SelectFilter::make('estado')->label('Estado')->options(['sin_asignar' => 'Sin asignar', 'tardia' => 'Tardía']),
            ])
            ->recordActions([
                Action::make('descartar')->label('Descartar')->icon(Heroicon::OutlinedArchiveBox)->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('La foto deja de estar pendiente (no es una llegada, está repetida o no se ve). Queda en la auditoría.')
                    ->schema([Textarea::make('motivo')->label('Motivo')->required()->minLength(5)->maxLength(300)])
                    ->action(function (Evidencia $record, array $data): void {
                        try {
                            app(ServicioLlegadas::class)->descartar((string) $record->id, (string) $data['motivo'],
                                (int) auth()->user()->persona_id, request()->ip());
                        } catch (DatosInvalidos $e) {
                            Notification::make()->title('No se pudo descartar')->body(implode(' ', $e->errores))->danger()->send();

                            throw new Halt;
                        }
                        Notification::make()->title('Foto descartada')->success()->send();
                    }),
            ])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return ['index' => ListarEvidencias::route('/')];
    }
}
