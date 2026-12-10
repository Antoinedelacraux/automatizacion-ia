<?php

namespace App\Filament\Resources\Viajes\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Historial del viaje (RN-3.14, CA-N11): una fila por campo, con actor, canal y mensaje original. Solo lectura. */
class HistorialRelationManager extends RelationManager
{
    protected static string $relationship = 'historial';

    protected static ?string $title = 'Historial';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Fecha')->dateTime('d/m/Y H:i', 'America/Lima')->sortable(),
                TextColumn::make('version')->label('Versión'),
                TextColumn::make('accion')->label('Acción')->badge()->color('gray'),
                TextColumn::make('lote_codigo')->label('Lote')->placeholder('—'),
                TextColumn::make('campo')->label('Campo')->placeholder('—'),
                TextColumn::make('valor_anterior')->label('Antes')->placeholder('—')->wrap(),
                TextColumn::make('valor_nuevo')->label('Después')->placeholder('—')->wrap(),
                TextColumn::make('actor.nombre')->label('Actor')->placeholder('Sistema'),
                TextColumn::make('canal')->label('Canal'),
                TextColumn::make('mensaje_texto')->label('Mensaje')->placeholder('—')->limit(60)->wrap()
                    ->tooltip(fn ($record) => $record->mensaje_texto),
            ])
            ->defaultSort('id', 'desc')
            ->headerActions([])->recordActions([])->toolbarActions([]);
    }
}
