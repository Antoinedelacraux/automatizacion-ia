<?php

namespace App\Filament\Resources\MensajesRecibidos;

use App\Filament\Resources\MensajesRecibidos\Pages\ListarMensajesRecibidos;
use App\Models\MensajeEntrante;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Mensajes recibidos y su resultado (CA-M03). Requiere `panel.monitor` con alcance global. Sin números de teléfono
 * ni payload crudo (Ley 29733): solo la persona identificada, el texto y lo que hizo el sistema.
 */
class MensajeEntranteResource extends Resource
{
    protected static ?string $model = MensajeEntrante::class;

    protected static ?string $slug = 'mensajes-recibidos';

    protected static ?string $modelLabel = 'mensaje recibido';

    protected static ?string $pluralModelLabel = 'mensajes recibidos';

    protected static ?string $navigationLabel = 'Mensajes recibidos';

    protected static string|UnitEnum|null $navigationGroup = 'Monitoreo';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?int $navigationSort = 2;

    public const ESTADOS = ['recibido' => 'Recibido', 'ignorado' => 'Ignorado', 'no_autorizado' => 'No autorizado',
        'procesando' => 'Procesando', 'procesado' => 'Procesado', 'esperando_respuesta' => 'Esperando respuesta',
        'duplicado' => 'Duplicado', 'error' => 'Error'];

    public static function canViewAny(): bool
    {
        $u = auth()->user();

        return $u !== null && $u->puede('panel.acceso') && $u->puede('panel.monitor');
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
        return parent::getEloquentQuery()->with('persona')
            ->select(['id', 'persona_id', 'tipo', 'texto', 'enviado_en', 'recibido_en', 'estado', 'intencion',
                'interpretado_por', 'resultado']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('recibido_en')->label('Recibido')->dateTime('d/m/Y H:i:s', 'America/Lima')->sortable(),
                TextColumn::make('persona.nombre')->label('Persona')->placeholder('No identificada'),
                TextColumn::make('tipo')->label('Tipo')->badge()->color('gray'),
                TextColumn::make('texto')->label('Texto')->limit(60)->placeholder('—')->wrap(),
                TextColumn::make('estado')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => self::ESTADOS[$state] ?? $state)
                    ->color(fn (string $state) => ['procesado' => 'success', 'error' => 'danger', 'no_autorizado' => 'danger',
                        'esperando_respuesta' => 'warning', 'duplicado' => 'gray', 'ignorado' => 'gray'][$state] ?? 'info'),
                TextColumn::make('intencion')->label('Intención')->placeholder('—'),
                TextColumn::make('interpretado_por')->label('Interpretó')->placeholder('—')->toggleable(),
                TextColumn::make('resultado.motivo')->label('Resultado')->placeholder('—')->toggleable(),
            ])
            ->defaultSort('recibido_en', 'desc')
            ->filters([
                SelectFilter::make('estado')->label('Estado')->options(self::ESTADOS),
                SelectFilter::make('tipo')->label('Tipo')->options(['texto' => 'Texto', 'imagen' => 'Imagen', 'edicion' => 'Edición', 'otro' => 'Otro']),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return ['index' => ListarMensajesRecibidos::route('/')];
    }
}
