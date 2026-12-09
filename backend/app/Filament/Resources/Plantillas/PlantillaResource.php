<?php

namespace App\Filament\Resources\Plantillas;

use App\Dominio\Plantillas\MotorPlantillas;
use App\Dominio\Plantillas\PlantillaInvalida;
use App\Dominio\Plantillas\ServicioPlantillas;
use App\Filament\Concerns\Servicio;
use App\Filament\Opciones;
use App\Filament\Resources\Plantillas\Pages\EditarPlantilla;
use App\Filament\Resources\Plantillas\Pages\ListarPlantillas;
use App\Filament\Resources\Plantillas\RelationManagers\VersionesRelationManager;
use App\Models\Plantilla;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Plantillas de notificación (fase 3.5, CA-T01–T08): editor con vista previa en vivo, versiones, publicación,
 * restauración, plantillas por rol y envío de prueba. Los cambios pasan por ServicioPlantillas.
 */
class PlantillaResource extends Resource
{
    public const PERMISOS = ['panel.plantillas.editar', 'panel.plantillas.publicar', 'panel.plantillas.prueba'];

    private const EMOJIS = ['🚛', '📅', '🕒', '🏡', '📍', '🚘', '👤', '🍇', '📊', '✅', '🏁', '⏱️', '✏️', '⚠️', '❌'];

    protected static ?string $model = Plantilla::class;

    protected static ?string $slug = 'plantillas';

    protected static ?string $modelLabel = 'plantilla';

    protected static ?string $pluralModelLabel = 'plantillas';

    protected static ?string $navigationLabel = 'Plantillas';

    protected static string|UnitEnum|null $navigationGroup = 'Configuración';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'nombre';

    public static function puede(string $permiso): bool
    {
        return auth()->user()?->puede($permiso) ?? false;
    }

    private static function autorizado(): bool
    {
        return collect(self::PERMISOS)->contains(fn ($p) => self::puede($p));
    }

    public static function canViewAny(): bool
    {
        return self::autorizado();
    }

    public static function canView(Model $record): bool
    {
        return self::autorizado();
    }

    public static function canEdit(Model $record): bool
    {
        return self::autorizado();
    }

    public static function canCreate(): bool
    {
        return false;   // las generales vienen de las migraciones; las de rol, con la acción «Plantilla para un rol»
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Grid::make(['default' => 1, 'lg' => 2])->schema([
                Section::make('Editor')
                    ->description('Edita títulos, textos, emojis, el orden y los campos visibles. Las variables van entre llaves dobles.')
                    ->schema([
                        Textarea::make('cuerpo')->label('Mensaje')->id('plantilla-cuerpo')->rows(18)->required()
                            ->maxLength(MotorPlantillas::MAX_CARACTERES)->live(debounce: 600)
                            ->extraInputAttributes(['style' => 'font-family: ui-monospace, monospace']),
                        View::make('filament.plantillas.variables')
                            ->viewData(fn (?Plantilla $record) => ['grupos' => [
                                ['titulo' => 'Variables (clic para insertar)', 'destino' => 'plantilla-cuerpo', 'items' => self::variables($record)],
                                ['titulo' => 'Emojis', 'destino' => 'plantilla-cuerpo', 'items' => array_map(fn ($e) => ['nombre' => $e, 'insertar' => $e, 'descripcion' => ''], self::EMOJIS)],
                            ]]),
                        Textarea::make('fragmento_lote')->label('Fragmento de cada lote (arma {{detalle_lotes}})')->id('plantilla-fragmento')
                            ->rows(5)->maxLength(MotorPlantillas::MAX_CARACTERES)->live(debounce: 600)
                            ->extraInputAttributes(['style' => 'font-family: ui-monospace, monospace'])
                            ->visible(fn (?Plantilla $record) => self::camposLote($record) !== []),
                        View::make('filament.plantillas.variables')
                            ->viewData(fn (?Plantilla $record) => ['grupos' => [
                                ['titulo' => 'Campos del lote', 'destino' => 'plantilla-fragmento', 'items' => self::camposLote($record)],
                            ]])
                            ->visible(fn (?Plantilla $record) => self::camposLote($record) !== []),
                        TextInput::make('nota')->label('Nota de la versión')->maxLength(200)->placeholder('Qué cambió (opcional)'),
                    ]),
                Section::make('Vista previa')->schema([
                    Select::make('muestra')->label('Datos')->dehydrated(false)->live()->default('ejemplo')->selectablePlaceholder(false)
                        ->options(fn (?Plantilla $record) => ['ejemplo' => 'Datos de ejemplo']
                            + (self::usaViaje($record) ? ['viaje' => 'Un viaje real'] : [])),
                    Select::make('viaje_id')->label('Viaje')->dehydrated(false)->live()->searchable()
                        ->options(fn () => Opciones::viajesVisibles(Servicio::actor()))
                        ->visible(fn (Get $get) => $get('muestra') === 'viaje'),
                    Html::make(fn (Get $get, ?Plantilla $record) => self::previa($record, $get)),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')->label('Plantilla')->searchable()->sortable()->wrap(),
                TextColumn::make('rol_codigo')->label('Audiencia')->badge()->placeholder('General')
                    ->formatStateUsing(fn (?string $state) => $state ?? 'General'),
                TextColumn::make('publicada.version')->label('Publicada')->placeholder('Sin publicar')
                    ->formatStateUsing(fn ($state) => "v{$state}"),
                TextColumn::make('pendiente')->label('Borrador')->badge()->color('warning')->placeholder('—')
                    ->getStateUsing(function (Plantilla $record) {
                        $u = app(ServicioPlantillas::class)->ultimaVersion((int) $record->id);

                        return $u !== null && $u->estado === 'borrador' ? "v{$u->version} sin publicar" : null;
                    }),
            ])
            ->defaultSort('tipo_codigo')
            ->recordActions([EditAction::make()->label('Abrir')])
            ->toolbarActions([]);
    }

    public static function getRelations(): array
    {
        return [VersionesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListarPlantillas::route('/'),
            'edit' => EditarPlantilla::route('/{record}/editar'),
        ];
    }

    /**
     * Ejecuta una operación de ServicioPlantillas: si la plantilla no es válida, notificación con el detalle y, con
     * $campo, el error junto a ese campo del formulario; si no, detiene la acción.
     */
    public static function conErrores(callable $operacion, ?string $campo = null): mixed
    {
        try {
            return $operacion();
        } catch (PlantillaInvalida $e) {
            Notification::make()->danger()->title('No se guardó')->body(implode("\n", $e->errores))->persistent()->send();
            if ($campo !== null) {
                throw ValidationException::withMessages(["data.{$campo}" => implode(' ', $e->errores)]);
            }
            throw new Halt;
        }
    }

    // ------------------------------------------------------------------ apoyo

    /** @return list<array{nombre:string, insertar:string, descripcion:string}> */
    private static function variables(?Plantilla $record): array
    {
        if ($record === null) {
            return [];
        }

        return collect(app(MotorPlantillas::class)->catalogo($record->tipo_codigo))
            ->map(fn ($v) => ['nombre' => $v->nombre, 'descripcion' => (string) $v->descripcion,
                'insertar' => $v->es_lista ? "{{#{$v->nombre}}}\n{{/{$v->nombre}}}" : "{{{$v->nombre}}}"])
            ->sortBy('nombre')->values()->all();
    }

    /** @return list<array{nombre:string, insertar:string, descripcion:string}> */
    private static function camposLote(?Plantilla $record): array
    {
        if ($record === null) {
            return [];
        }
        $catalogo = app(MotorPlantillas::class)->catalogo($record->tipo_codigo);
        $campos = $catalogo['detalle_lotes']->campos ?? $catalogo['lotes']->campos ?? [];

        return array_map(fn ($c) => ['nombre' => $c, 'insertar' => "{{{$c}}}", 'descripcion' => "Campo {$c} del lote"], $campos);
    }

    private static function usaViaje(?Plantilla $record): bool
    {
        return $record !== null && DB::table('notif.variables')->where('tipo_codigo', $record->tipo_codigo)
            ->where('nombre', 'codigo_viaje')->exists();
    }

    private static function previa(?Plantilla $record, Get $get): HtmlString
    {
        if ($record === null) {
            return new HtmlString('');
        }
        $viaje = $get('muestra') === 'viaje' ? $get('viaje_id') : null;
        $r = app(ServicioPlantillas::class)->vistaPrevia($record->tipo_codigo, (string) $get('cuerpo'),
            $get('fragmento_lote'), $viaje === null ? null : (string) $viaje, Servicio::actor());

        return new HtmlString(view('filament.plantillas.vista-previa', ['r' => $r])->render());
    }
}
