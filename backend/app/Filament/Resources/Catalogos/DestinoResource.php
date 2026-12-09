<?php

namespace App\Filament\Resources\Catalogos;

use App\Filament\Opciones;
use App\Filament\Resources\Catalogos\Pages\GestionarDestino;
use App\Models\Destino;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DestinoResource extends RecursoCatalogo
{
    protected static ?string $model = Destino::class;

    protected static ?string $slug = 'destinos';

    protected static string $tipoCatalogo = 'destino';

    protected static ?string $modelLabel = 'destino';

    protected static ?string $pluralModelLabel = 'destinos';

    protected static ?string $navigationLabel = 'Destinos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('codigo')->label('Código')->required()->maxLength(30)
                ->helperText('Como lo escriben en WhatsApp; se guarda en mayúsculas sin tildes.'),
            TextInput::make('nombre')->label('Nombre')->required()->maxLength(120),
            TagsInput::make('alias')->label('Alias')->placeholder('Otra forma de escribirlo')
                ->helperText('Variantes que el parser debe reconocer (p. ej. «STA ROSA»).'),
            Toggle::make('activo')->label('Activo')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::tabla($table, [
            TextColumn::make('codigo')->label('Código')->searchable()->sortable(),
            TextColumn::make('nombre')->label('Nombre')->searchable()->toggleable(),
            TextColumn::make('alias')->label('Alias')->badge()->toggleable(),
        ])->defaultSort('codigo');
    }

    public static function getPages(): array
    {
        return ['index' => GestionarDestino::route('/')];
    }
}
