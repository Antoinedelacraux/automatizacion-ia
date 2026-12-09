<?php

namespace App\Filament\Resources\Catalogos;

use App\Filament\Opciones;
use App\Filament\Resources\Catalogos\Pages\GestionarRuta;
use App\Models\Ruta;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class RutaResource extends RecursoCatalogo
{
    protected static ?string $model = Ruta::class;

    protected static ?string $slug = 'rutas';

    protected static string $tipoCatalogo = 'ruta';

    protected static ?string $modelLabel = 'ruta';

    protected static ?string $pluralModelLabel = 'rutas';

    protected static ?string $navigationLabel = 'Rutas';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('fundo_id')->label('Fundo')->options(fn () => Opciones::fundos())->required()->searchable(),
            Select::make('destino_id')->label('Destino')->options(fn () => Opciones::destinos())->required()->searchable(),
            TextInput::make('tiempo_estimado_min')->label('Tiempo estimado')->suffix('min')->numeric()->integer()
                ->minValue(1)->maxValue(2880)->required()
                ->helperText('Base del seguimiento: salida + tiempo estimado + tolerancia.'),
            Toggle::make('activo')->label('Activo')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::tabla($table, [
            TextColumn::make('fundo.codigo')->label('Fundo')->sortable(),
            TextColumn::make('destino.codigo')->label('Destino')->sortable(),
            TextColumn::make('tiempo_estimado_min')->label('Tiempo estimado')->suffix(' min')->sortable(),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => GestionarRuta::route('/')];
    }
}
