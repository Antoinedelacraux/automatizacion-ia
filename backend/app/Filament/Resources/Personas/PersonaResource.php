<?php

namespace App\Filament\Resources\Personas;

use App\Dominio\Permisos\ServicioMatriz;
use App\Dominio\Personas\ServicioPersonas;
use App\Filament\Concerns\ConPermiso;
use App\Filament\Opciones;
use App\Filament\Resources\Personas\Pages\CrearPersona;
use App\Filament\Resources\Personas\Pages\EditarPersona;
use App\Filament\Resources\Personas\Pages\ListarPersonas;
use App\Models\Persona;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** Personas: alta y edición en una sola pantalla (CA-P03) con las salvaguardas de RN-10. Permiso panel.personas. */
class PersonaResource extends Resource
{
    use ConPermiso;

    protected static string $permiso = 'panel.personas';

    protected static ?string $model = Persona::class;

    protected static ?string $modelLabel = 'persona';

    protected static ?string $pluralModelLabel = 'personas';

    protected static ?string $navigationLabel = 'Personas';

    protected static string|UnitEnum|null $navigationGroup = 'Personas y permisos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $slug = 'personas';

    public static function form(Schema $schema): Schema
    {
        $fundoOpcional = fn (string $vacio) => Select::make('fundo_id')->label('Fundo')
            ->options(fn () => Opciones::fundos())->placeholder($vacio)->searchable();

        return $schema->columns(1)->components([
            Section::make('Datos')->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('nombre')->label('Nombre')->required()->minLength(3)->maxLength(120),
                Toggle::make('activo')->label('Activo')->default(true)
                    ->helperText('Desactivar detiene sus envíos pendientes y su acceso al bot y al panel.'),
                Toggle::make('es_prueba')->label('Persona de prueba')
                    ->helperText('Solo las personas de prueba reciben mensajes en modo allowlist.'),
                Textarea::make('notas')->label('Notas')->maxLength(2000)->columnSpanFull(),
            ]),

            Section::make('Números de WhatsApp')->schema([
                Repeater::make('numeros')->hiddenLabel()->defaultItems(0)->addActionLabel('Agregar número')
                    ->columns(['default' => 1, 'sm' => 2])->schema([
                        TextInput::make('numero')->label('Número')->tel()->required()->placeholder('+51 900 000 001')
                            ->helperText('Formato internacional; un celular peruano de 9 dígitos recibe el +51.'),
                        Toggle::make('es_destino')->label('Recibe mensajes')->default(true),
                    ]),
            ]),

            Section::make('Roles')
                ->description('Sin fundo = todos los fundos. Solo puedes asignar lo que tú tienes; el rol ADMIN requiere «panel.roles.admin».')
                ->schema([
                    Repeater::make('roles')->hiddenLabel()->defaultItems(0)->addActionLabel('Agregar rol')
                        ->columns(['default' => 1, 'sm' => 3])->schema([
                            Select::make('rol')->label('Rol')->options(fn () => Opciones::roles())->required(),
                            $fundoOpcional('Todos los fundos'),
                            DatePicker::make('vigente_hasta')->label('Vigente hasta')->native(false),
                        ]),
                ]),

            Section::make('Permisos especiales')
                ->description('Excepciones a los roles: «denegar» gana a «permitir», y «permitir» gana al rol.')
                ->collapsible()->schema([
                    Repeater::make('permisos')->hiddenLabel()->defaultItems(0)->addActionLabel('Agregar excepción')
                        ->columns(['default' => 1, 'sm' => 2])->schema([
                            Select::make('permiso')->label('Permiso')->options(fn () => Opciones::permisos())->required()->searchable(),
                            $fundoOpcional('Todos los fundos'),
                            Select::make('efecto')->label('Efecto')->options(['permitir' => 'Permitir', 'denegar' => 'Denegar'])->required(),
                            TextInput::make('motivo')->label('Motivo')->required()->minLength(5)->maxLength(500),
                        ]),
                ]),

            Section::make('Notificaciones')
                ->description('Qué mensajes recibe y de qué fundos. Solo los tipos y fundos para los que tiene permiso «notif.*».')
                ->headerActions([
                    Action::make('sugeridas')->label('Agregar las sugeridas por sus roles')->icon(Heroicon::OutlinedSparkles)
                        ->action(function (Get $get, Set $set): void {
                            $actuales = array_values($get('suscripciones') ?? []);
                            $claves = array_map(fn ($s) => ($s['tipo_codigo'] ?? '').'|'.($s['fundo_id'] ?? ''), $actuales);
                            foreach (app(ServicioPersonas::class)->suscripcionesSugeridas(array_values($get('roles') ?? [])) as $s) {
                                if (! in_array($s['tipo_codigo'].'|'.($s['fundo_id'] ?? ''), $claves, true)) {
                                    $actuales[] = $s;
                                }
                            }
                            $set('suscripciones', $actuales);
                        }),
                ])
                ->schema([
                    Repeater::make('suscripciones')->hiddenLabel()->defaultItems(0)->addActionLabel('Agregar notificación')
                        ->columns(['default' => 1, 'sm' => 2])->schema([
                            Select::make('tipo_codigo')->label('Notificación')->options(fn () => Opciones::tiposSuscribibles())->required(),
                            $fundoOpcional('Todos sus fundos'),
                        ]),
                ]),

            Section::make('Permisos efectivos')->visibleOn('edit')->collapsible()->collapsed()->schema([
                Html::make(fn (?Persona $record) => $record === null ? '' : new HtmlString(view('filament.personas.efectivos',
                    ['filas' => app(ServicioMatriz::class)->efectivos((int) $record->id)])->render())),
            ]),

            Section::make('Actividad')->visibleOn('edit')->collapsible()->collapsed()
                ->description('Últimos mensajes recibidos y enviados, cambios en viajes y cambios de configuración.')
                ->schema([
                    Html::make(fn (?Persona $record) => $record === null ? '' : new HtmlString(view('filament.personas.actividad',
                        ['a' => app(ServicioPersonas::class)->actividad((int) $record->id)])->render())),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')->label('Nombre')->searchable()->sortable(),
                TextColumn::make('roles')->label('Roles')->badge()
                    ->getStateUsing(fn (Persona $record) => DB::table('iam.persona_roles as pr')
                        ->leftJoin('transporte.fundos as f', 'f.id', '=', 'pr.fundo_id')->where('pr.persona_id', $record->id)
                        ->orderBy('pr.rol')->get(['pr.rol', 'f.codigo'])
                        ->map(fn ($r) => $r->rol.' · '.($r->codigo ?? 'todos'))->all()),
                TextColumn::make('numeros')->label('Números')
                    ->getStateUsing(fn (Persona $record) => DB::table('iam.identidades')->where('persona_id', $record->id)
                        ->where('activo', true)->count()),
                IconColumn::make('es_prueba')->label('Prueba')->boolean(),
                IconColumn::make('activo')->label('Activo')->boolean(),
            ])
            ->defaultSort('nombre')
            ->filters([
                TernaryFilter::make('activo')->label('Activo')->default(true),
                SelectFilter::make('rol')->label('Rol')->options(fn () => Opciones::roles())
                    ->query(fn (Builder $q, array $data) => $data['value']
                        ? $q->whereExists(fn ($s) => $s->from('iam.persona_roles')->whereColumn('persona_id', 'iam.personas.id')
                            ->where('rol', $data['value']))
                        : $q),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListarPersonas::route('/'),
            'create' => CrearPersona::route('/crear'),
            'edit' => EditarPersona::route('/{record}/editar'),
        ];
    }
}
