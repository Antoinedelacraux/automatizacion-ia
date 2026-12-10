<?php

namespace App\Filament\Resources\Viajes\RelationManagers;

use App\Filament\Resources\Viajes\ViajeResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Fotos de llegada del viaje (CA-L08): solo con `evidencia.ver` sobre el fundo. Cada foto se abre en /evidencias/{id}
 * con la sesión del panel; el controlador vuelve a comprobar el permiso y audita cada consulta.
 */
class EvidenciasRelationManager extends RelationManager
{
    protected static string $relationship = 'evidencias';

    protected static ?string $title = 'Fotos de llegada';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return ViajeResource::puede('evidencia.ver', $ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('recibida_en')->label('Recibida')->dateTime('d/m/Y H:i', 'America/Lima')->sortable(),
                TextColumn::make('estado')->label('Estado')->badge()->color('gray'),
                TextColumn::make('persona.nombre')->label('Enviada por'),
                TextColumn::make('nota')->label('Nota')->placeholder('—')->wrap(),
                TextColumn::make('ver')->label('Foto')
                    ->state(fn ($record) => $record->archivo_purgado_en === null ? 'Ver foto' : 'Eliminada (retención)')
                    ->color(fn ($record) => $record->archivo_purgado_en === null ? 'primary' : 'gray')
                    ->url(fn ($record) => $record->archivo_purgado_en === null
                        ? route('evidencia.ver', ['evidencia' => $record->id]) : null, shouldOpenInNewTab: true),
            ])
            ->defaultSort('recibida_en')
            ->headerActions([])->recordActions([])->toolbarActions([]);
    }
}
