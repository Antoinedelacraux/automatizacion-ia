<?php

namespace App\Filament\Resources\Catalogos;

use App\Filament\Opciones;
use App\Filament\Resources\Catalogos\Pages\GestionarVehiculo;
use App\Models\Vehiculo;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class VehiculoResource extends RecursoCatalogo
{
    protected static ?string $model = Vehiculo::class;

    protected static ?string $slug = 'vehiculos';

    protected static string $tipoCatalogo = 'vehiculo';

    protected static ?string $modelLabel = 'vehículo';

    protected static ?string $pluralModelLabel = 'vehículos';

    protected static ?string $navigationLabel = 'Vehículos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('placa')->label('Placa')->required()->maxLength(12)
                ->formatStateUsing(fn ($record) => $record?->placa_display)->helperText('Se guarda sin guiones ni espacios.'),
            TextInput::make('marca')->label('Marca')->maxLength(60),
            Toggle::make('activo')->label('Activo')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::tabla($table, [
            TextColumn::make('placa_display')->label('Placa')->searchable(['placa', 'placa_display'])->sortable(['placa']),
            TextColumn::make('marca')->label('Marca')->searchable()->toggleable(),
        ])->defaultSort('placa');
    }

    public static function getPages(): array
    {
        return ['index' => GestionarVehiculo::route('/')];
    }
}
