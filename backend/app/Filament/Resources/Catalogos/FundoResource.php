<?php

namespace App\Filament\Resources\Catalogos;

use App\Filament\Opciones;
use App\Filament\Resources\Catalogos\Pages\GestionarFundo;
use App\Models\Fundo;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class FundoResource extends RecursoCatalogo
{
    protected static ?string $model = Fundo::class;

    protected static ?string $slug = 'fundos';

    protected static string $tipoCatalogo = 'fundo';

    protected static ?string $modelLabel = 'fundo';

    protected static ?string $pluralModelLabel = 'fundos';

    protected static ?string $navigationLabel = 'Fundos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('codigo')->label('Código')->required()->maxLength(30)
                ->helperText('Como lo escriben en WhatsApp; se guarda en mayúsculas sin tildes.'),
            TextInput::make('nombre')->label('Nombre')->required()->maxLength(120),
            TagsInput::make('alias')->label('Alias')->placeholder('Otra forma de escribirlo')
                ->helperText('Variantes que el parser debe reconocer (p. ej. «STA ROSA»).'),
            TextInput::make('prefijo_viaje')->label('Prefijo del código de viaje')->required()->maxLength(4)
                ->helperText('2 a 4 letras; los viajes se numeran PRC-AAMMDD-NNN.'),
            Toggle::make('activo')->label('Activo')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::tabla($table, [
            TextColumn::make('codigo')->label('Código')->searchable()->sortable(),
            TextColumn::make('nombre')->label('Nombre')->searchable()->toggleable(),
            TextColumn::make('alias')->label('Alias')->badge()->toggleable(),
            TextColumn::make('prefijo_viaje')->label('Prefijo'),
        ])->defaultSort('codigo');
    }

    public static function getPages(): array
    {
        return ['index' => GestionarFundo::route('/')];
    }
}
