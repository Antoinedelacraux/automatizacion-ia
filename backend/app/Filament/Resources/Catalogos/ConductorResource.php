<?php

namespace App\Filament\Resources\Catalogos;

use App\Filament\Opciones;
use App\Filament\Resources\Catalogos\Pages\GestionarConductor;
use App\Models\Conductor;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ConductorResource extends RecursoCatalogo
{
    protected static ?string $model = Conductor::class;

    protected static ?string $slug = 'conductores';

    protected static string $tipoCatalogo = 'conductor';

    protected static ?string $modelLabel = 'conductor';

    protected static ?string $pluralModelLabel = 'conductores';

    protected static ?string $navigationLabel = 'Conductores';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('nombre')->label('Nombre')->required()->maxLength(120),
            TextInput::make('licencia')->label('Licencia')->maxLength(20)
                ->helperText('Clave para vincular los viajes registrados por WhatsApp.'),
            Select::make('persona_id')->label('Persona (su número envía las fotos de llegada)')
                ->options(fn () => Opciones::personas())->searchable()->placeholder('Sin vincular'),
            Toggle::make('activo')->label('Activo')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::tabla($table, [
            TextColumn::make('nombre')->label('Nombre')->searchable()->sortable(),
            TextColumn::make('licencia')->label('Licencia')->searchable()->toggleable(),
            TextColumn::make('persona.nombre')->label('Persona vinculada')->placeholder('Sin vincular'),
        ])->defaultSort('nombre');
    }

    public static function getPages(): array
    {
        return ['index' => GestionarConductor::route('/')];
    }
}
