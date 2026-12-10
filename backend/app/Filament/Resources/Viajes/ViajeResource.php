<?php

namespace App\Filament\Resources\Viajes;

use App\Dominio\Operaciones\ServicioOperaciones;
use App\Dominio\Permisos\EvaluadorPermisos;
use App\Dominio\Viajes\DatosViaje;
use App\Filament\Concerns\Servicio;
use App\Filament\Resources\Viajes\Pages\CorregirViaje;
use App\Filament\Resources\Viajes\Pages\ListarViajes;
use App\Filament\Resources\Viajes\RelationManagers\EvidenciasRelationManager;
use App\Filament\Resources\Viajes\RelationManagers\HistorialRelationManager;
use App\Filament\Resources\Viajes\RelationManagers\LotesRelationManager;
use App\Models\Viaje;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Monitor de viajes (fase 3.8, CA-M01/M02): lista de los fundos visibles con filtros por placa, conductor, fundo,
 * destino, estado y fechas, pestañas por estado con conteos y exportación CSV (ListarViajes). Corrección desde el
 * panel con ServicioOperaciones (fase 3.6, CA-N15: mismo historial y notificaciones que WhatsApp, canal «panel»).
 */
class ViajeResource extends Resource
{
    protected static ?string $model = Viaje::class;

    protected static ?string $slug = 'viajes';

    protected static ?string $modelLabel = 'viaje';

    protected static ?string $pluralModelLabel = 'viajes';

    protected static ?string $navigationLabel = 'Viajes';

    protected static string|UnitEnum|null $navigationGroup = 'Operación';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'codigo';

    /** Campo de la operación → campo del formulario (para mostrar el error junto al campo). */
    public const CAMPOS_FORMULARIO = ['placa' => 'placa', 'conductor' => 'conductor', 'licencia' => 'licencia',
        'marca' => 'marca', 'fundo' => 'fundo_id', 'destino' => 'destino_id', 'fecha_salida' => 'fecha_salida',
        'hora_salida' => 'fecha_salida', 'ganchos' => 'ganchos', 'cobertores' => 'cobertores'];

    /** Fundos sobre los que el usuario tiene el permiso (una vez por petición). @return list<int> */
    public static function fundosCon(string $permiso): array
    {
        $persona = auth()->user()?->activo ? auth()->user()->persona_id : null;

        return $persona === null ? [] : self::fundosDe((int) $persona, $permiso);
    }

    /** once() distingue por los argumentos: la persona forma parte de la clave. */
    private static function fundosDe(int $persona, string $permiso): array
    {
        return once(fn () => DB::table('transporte.fundos')->pluck('id')
            ->filter(fn ($f) => app(EvaluadorPermisos::class)->puede($persona, $permiso, (int) $f))
            ->map(fn ($f) => (int) $f)->values()->all());
    }

    /** @return list<int> */
    public static function fundosVisibles(): array
    {
        return array_values(array_unique(array_merge(self::fundosCon('viaje.ver'), self::fundosCon('viaje.corregir'),
            self::fundosCon('viaje.cancelar'), self::fundosCon('viaje.regularizar'))));
    }

    public static function puede(string $permiso, Viaje $viaje): bool
    {
        return in_array((int) $viaje->fundo_id, self::fundosCon($permiso), true);
    }

    public static function canViewAny(): bool
    {
        return (auth()->user()?->puede('panel.acceso') ?? false) && self::fundosVisibles() !== [];
    }

    public static function canView(Model $record): bool
    {
        return in_array((int) $record->fundo_id, self::fundosVisibles(), true);
    }

    public static function canEdit(Model $record): bool
    {
        return self::puede('viaje.corregir', $record) || self::puede('viaje.cancelar', $record)
            || self::puede('viaje.regularizar', $record);
    }

    public static function canCreate(): bool
    {
        return false;   // las salidas llegan por WhatsApp
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('fundo_id', self::fundosVisibles());
    }

    /** Texto de búsqueda sin espacios ni guiones, con los comodines de LIKE escapados. */
    public static function patron(string $texto, bool $placa = false): string
    {
        $t = $placa ? preg_replace('/[^A-Za-z0-9]/', '', mb_strtoupper($texto)) : trim($texto);

        return '%'.addcslashes((string) $t, '%_\\').'%';
    }

    public static function form(Schema $schema): Schema
    {
        $bloqueado = fn (?Viaje $record) => $record === null || $record->estado === 'CANCELADO' || ! self::puede('viaje.corregir', $record);

        return $schema->columns(1)->components([
            Section::make('Datos de la salida')
                ->description('Cada cambio queda en el historial (una fila por campo) y se notifica a los suscriptores, igual que por WhatsApp.')
                ->disabled($bloqueado)
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextInput::make('placa')->label('Placa')->required()->maxLength(10),
                    TextInput::make('conductor')->label('Conductor')->required()->maxLength(120),
                    TextInput::make('licencia')->label('Licencia')->maxLength(20),
                    TextInput::make('marca')->label('Marca')->maxLength(40),
                    Select::make('fundo_id')->label('Fundo')->required()
                        ->options(fn (?Viaje $record) => DB::table('transporte.fundos')
                            ->where(fn ($q) => $q->where('activo', true)->whereIn('id', self::fundosCon('viaje.corregir'))
                                ->orWhere('id', $record?->fundo_id))
                            ->orderBy('codigo')->pluck('codigo', 'id')->all()),
                    Select::make('destino_id')->label('Destino')->required()
                        ->options(fn (?Viaje $record) => DB::table('transporte.destinos')
                            ->where(fn ($q) => $q->where('activo', true)->orWhere('id', $record?->destino_id))
                            ->orderBy('codigo')->pluck('codigo', 'id')->all()),
                    DateTimePicker::make('fecha_salida')->label('Salida')->required()->seconds(false)->timezone('America/Lima'),
                    TextInput::make('ganchos')->label('Ganchos')->integer()->minValue(0)->required(),
                    TextInput::make('cobertores')->label('Cobertores')->integer()->minValue(0)->required(),
                    Textarea::make('nota')->label('Motivo de la corrección')->required()->minLength(5)->maxLength(300)
                        ->columnSpanFull()->helperText('Queda en el historial del viaje.'),
                    Hidden::make('version'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['vehiculo', 'fundo', 'destino', 'conductor']))
            ->columns([
                TextColumn::make('codigo')->label('Código')->searchable()->sortable(),
                TextColumn::make('vehiculo.placa_display')->label('Placa'),
                TextColumn::make('conductor.nombre')->label('Conductor')->toggleable(),
                TextColumn::make('fundo.codigo')->label('Fundo'),
                TextColumn::make('destino.codigo')->label('Destino'),
                TextColumn::make('fecha_salida')->label('Salida')->dateTime('d/m/Y H:i', 'America/Lima')->sortable(),
                TextColumn::make('llegada_en')->label('Llegada')->dateTime('d/m/Y H:i', 'America/Lima')->placeholder('—')
                    ->toggleable(),
                TextColumn::make('tiempo_traslado_min')->label('Traslado')->placeholder('—')->toggleable()
                    ->formatStateUsing(fn ($state) => $state === null ? null : intdiv((int) $state, 60).':'.str_pad((string) ((int) $state % 60), 2, '0', STR_PAD_LEFT)),
                TextColumn::make('estado')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => DatosViaje::ESTADOS[$state] ?? $state)
                    ->color(fn (string $state) => ['EN_TRANSITO' => 'info', 'LLEGADA_PENDIENTE' => 'warning',
                        'LLEGADA_CONFIRMADA' => 'success', 'CANCELADO' => 'danger'][$state] ?? 'gray'),
                TextColumn::make('total_jabas')->label('Jabas')->numeric(),
                TextColumn::make('total_parihuelas')->label('Parihuelas')->numeric(),
                TextColumn::make('version')->label('Versión')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('fecha_salida', 'desc')
            ->filters([
                Filter::make('placa')->schema([TextInput::make('placa')->label('Placa')->maxLength(10)])
                    ->query(fn (Builder $query, array $data) => $query->when(filled($data['placa'] ?? null), fn ($q) => $q->whereIn('vehiculo_id',
                        DB::table('transporte.vehiculos')->select('id')->where('placa', 'like', self::patron($data['placa'], true)))))
                    ->indicateUsing(fn (array $data) => filled($data['placa'] ?? null) ? 'Placa: '.$data['placa'] : null),
                Filter::make('conductor')->schema([TextInput::make('conductor')->label('Conductor')->maxLength(60)])
                    ->query(fn (Builder $query, array $data) => $query->when(filled($data['conductor'] ?? null), fn ($q) => $q->whereIn('conductor_id',
                        DB::table('transporte.conductores')->select('id')->where('nombre', 'ilike', self::patron($data['conductor'])))))
                    ->indicateUsing(fn (array $data) => filled($data['conductor'] ?? null) ? 'Conductor: '.$data['conductor'] : null),
                SelectFilter::make('fundo_id')->label('Fundo')
                    ->options(fn () => DB::table('transporte.fundos')->whereIn('id', self::fundosVisibles())->orderBy('codigo')->pluck('codigo', 'id')->all()),
                SelectFilter::make('destino_id')->label('Destino')
                    ->options(fn () => DB::table('transporte.destinos')->orderBy('codigo')->pluck('codigo', 'id')->all()),
                SelectFilter::make('estado')->label('Estado')->options(DatosViaje::ESTADOS),
                Filter::make('fechas')->columns(2)->schema([
                    DatePicker::make('desde')->label('Salida desde'),
                    DatePicker::make('hasta')->label('Salida hasta'),
                ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['desde'] ?? null, fn ($q, $f) => $q->where('fecha_salida', '>=', \Carbon\CarbonImmutable::parse($f, 'America/Lima')->startOfDay()->toIso8601String()))
                        ->when($data['hasta'] ?? null, fn ($q, $f) => $q->where('fecha_salida', '<', \Carbon\CarbonImmutable::parse($f, 'America/Lima')->startOfDay()->addDay()->toIso8601String())))
                    ->indicateUsing(fn (array $data) => array_values(array_filter([
                        ($data['desde'] ?? null) ? 'Desde '.\Carbon\CarbonImmutable::parse($data['desde'])->format('d/m/Y') : null,
                        ($data['hasta'] ?? null) ? 'Hasta '.\Carbon\CarbonImmutable::parse($data['hasta'])->format('d/m/Y') : null,
                    ]))),
            ])
            ->filtersFormColumns(2)
            ->recordActions([
                EditAction::make()->label('Corregir')->icon(Heroicon::OutlinedPencilSquare),
            ])
            ->toolbarActions([]);
    }

    public static function getRelations(): array
    {
        return [LotesRelationManager::class, EvidenciasRelationManager::class, HistorialRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListarViajes::route('/'),
            'edit' => CorregirViaje::route('/{record}/corregir'),
        ];
    }

    /** Operación del vocabulario de la IA (schema v2) armada desde el panel. */
    public static function op(string $op, ?string $campo = null, ?string $valor = null, ?int $loteId = null,
                              ?array $loteNuevo = null, ?string $motivo = null): array
    {
        return ['op' => $op, 'campo' => $campo, 'lote' => null, 'lote_id' => $loteId, 'valor_anterior' => null,
            'valor_nuevo' => $valor, 'delta' => null, 'lote_nuevo' => $loteNuevo, 'motivo' => $motivo];
    }

    /**
     * Ejecuta operaciones desde el panel. Errores: junto al campo (si se da $prefijo) o notificación; la acción no
     * se cierra (Halt).
     */
    public static function ejecutar(Viaje $viaje, string $intencion, array $ops, string $nota, ?int $version = null, ?string $prefijo = null): array
    {
        $r = app(ServicioOperaciones::class)->proponer((string) $viaje->getKey(), $intencion, $ops, [
            'actor_id' => Servicio::actor(), 'canal' => 'panel', 'interpretado_por' => 'panel',
            'texto' => 'Panel: '.mb_substr(trim($nota), 0, 300), 'ip' => Servicio::ip(), 'version_base' => $version,
        ]);
        if ($r['resultado'] === 'aplicada') {
            Notification::make()->success()->title($intencion === 'cancelar_viaje' ? 'Viaje cancelado' : 'Cambios aplicados')
                ->body(ServicioOperaciones::detalle($r['cambios']))->send();

            return $r;
        }
        $mensaje = $r['resultado'] === 'falta' ? $r['pregunta'] : $r['detalle'];
        if ($r['resultado'] === 'falta' && $prefijo !== null && isset($ops[$r['indice']])) {
            $campo = self::CAMPOS_FORMULARIO[$ops[$r['indice']]['campo'] ?? ''] ?? null;
            if ($campo !== null) {
                throw ValidationException::withMessages(["{$prefijo}.{$campo}" => $mensaje]);
            }
        }
        Notification::make()->danger()->persistent()
            ->title($r['resultado'] === 'conflicto' ? 'El viaje cambió mientras editabas' : 'No se aplicó')
            ->body($mensaje)->send();
        throw new Halt;
    }
}
