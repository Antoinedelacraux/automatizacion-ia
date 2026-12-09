<?php

namespace App\Filament\Pages;

use App\Dominio\Parametros\ParametroInvalido;
use App\Dominio\Parametros\ServicioParametros;
use App\Filament\Concerns\Servicio;
use App\Filament\Opciones;
use App\Models\Definicion;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * Parámetros operativos (CA-P08): formulario generado desde config.definiciones con rangos; valores por fundo, destino o
 * ruta con precedencia ruta → destino → fundo → global → por defecto. Permiso panel.parametros.
 */
class Parametros extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.parametros';

    protected static ?string $title = 'Parámetros';

    protected static ?string $slug = 'parametros';

    protected static string|UnitEnum|null $navigationGroup = 'Configuración';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    private const ALCANCES = ['global' => 'Global (todos)', 'fundo' => 'Un fundo', 'destino' => 'Un destino', 'ruta' => 'Una ruta'];

    public static function canAccess(): bool
    {
        return auth()->user()?->puede('panel.parametros') ?? false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Definicion::query())
            ->columns([
                TextColumn::make('clave')->label('Parámetro')->searchable()->fontFamily('mono')->wrap()
                    ->description(fn (Definicion $r) => $r->descripcion),
                TextColumn::make('global')->label('Valor global')
                    ->getStateUsing(fn (Definicion $r) => $this->formatear(app(ServicioParametros::class)->valor($r->clave), $r)),
                TextColumn::make('especificos')->label('Valores específicos')->badge()->color('gray')
                    ->getStateUsing(fn (Definicion $r) => $this->especificos($r)),
                TextColumn::make('rango')->label('Rango')->toggleable()
                    ->getStateUsing(fn (Definicion $r) => $r->minimo === null && $r->maximo === null ? '—'
                        : ($r->minimo ?? '…').' – '.($r->maximo ?? '…').($r->unidad ? " {$r->unidad}" : '')),
            ])
            ->defaultGroup(Group::make('grupo')->label('Grupo')->collapsible())
            ->defaultSort('clave')
            ->paginated(false)
            ->recordActions([
                Action::make('cambiar')->label('Cambiar')->icon(Heroicon::OutlinedPencilSquare)
                    ->modalHeading(fn (Definicion $r) => "Cambiar {$r->clave}")
                    ->modalDescription(fn (Definicion $r) => $r->descripcion)
                    ->schema(fn (Definicion $r) => [
                        ...$this->camposAlcance($r),
                        $this->campoValor($r),
                    ])
                    ->action(function (Definicion $record, array $data): void {
                        $this->exigirPermiso();
                        $this->guardarCon(fn () => app(ServicioParametros::class)->guardar($record->clave,
                            $this->convertir($record, $data['valor'] ?? null), $this->alcance($data), Servicio::actor(), 'panel', Servicio::ip()));
                        Notification::make()->success()->title('Parámetro guardado')->send();
                    }),
                Action::make('restablecer')->label('Restablecer')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                    ->modalHeading(fn (Definicion $r) => "Restablecer {$r->clave}")
                    ->modalDescription('Quita el valor del alcance elegido: vuelve a heredarse del nivel superior.')
                    ->schema(fn (Definicion $r) => $this->camposAlcance($r))
                    ->action(function (Definicion $record, array $data): void {
                        $this->exigirPermiso();
                        $this->guardarCon(fn () => app(ServicioParametros::class)->restablecer($record->clave,
                            $this->alcance($data), Servicio::actor(), 'panel', Servicio::ip()));
                        Notification::make()->success()->title('Valor restablecido')->send();
                    }),
            ]);
    }

    private function exigirPermiso(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    private function guardarCon(callable $f): void
    {
        try {
            $f();
        } catch (ParametroInvalido $e) {
            Notification::make()->danger()->title('No se guardó')->body($e->getMessage())->persistent()->send();
            throw new Halt;
        }
    }

    private function camposAlcance(Definicion $r): array
    {
        $alcances = array_intersect_key(self::ALCANCES, array_flip($r->alcances));

        return [
            Select::make('alcance')->label('Alcance')->options($alcances)->default('global')->required()->live()
                ->helperText('Precedencia: ruta → destino → fundo → global → valor por defecto.'),
            Select::make('fundo_id')->label('Fundo')->options(fn () => Opciones::fundos())->searchable()
                ->visible(fn (Get $get) => $get('alcance') === 'fundo')->required(fn (Get $get) => $get('alcance') === 'fundo'),
            Select::make('destino_id')->label('Destino')->options(fn () => Opciones::destinos())->searchable()
                ->visible(fn (Get $get) => $get('alcance') === 'destino')->required(fn (Get $get) => $get('alcance') === 'destino'),
            Select::make('ruta_id')->label('Ruta')->options(fn () => Opciones::rutas())->searchable()
                ->visible(fn (Get $get) => $get('alcance') === 'ruta')->required(fn (Get $get) => $get('alcance') === 'ruta'),
        ];
    }

    private function campoValor(Definicion $r): mixed
    {
        $actual = app(ServicioParametros::class)->valor($r->clave);

        return match ($r->tipo) {
            'booleano' => Toggle::make('valor')->label('Activado')->default((bool) $actual),
            'entero', 'decimal' => TextInput::make('valor')->label('Valor')->numeric()->required()->default($actual)
                ->integer($r->tipo === 'entero')->suffix($r->unidad)
                ->minValue($r->minimo === null ? null : (float) $r->minimo)->maxValue($r->maximo === null ? null : (float) $r->maximo),
            'hora' => TextInput::make('valor')->label('Hora (HH:MM)')->required()->default($actual)->regex('/^([01]\d|2[0-3]):[0-5]\d$/'),
            'json' => Textarea::make('valor')->label('Valor (JSON)')->required()->rows(4)
                ->default(json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)),
            default => TextInput::make('valor')->label('Valor')->required()->maxLength(500)->default($actual),
        };
    }

    private function convertir(Definicion $r, mixed $v): mixed
    {
        return match ($r->tipo) {
            'booleano' => (bool) $v,
            'entero' => is_numeric($v) && (string) (int) $v === (string) $v ? (int) $v : $v,
            'decimal' => is_numeric($v) ? (float) $v : $v,
            'json' => json_decode((string) $v, true) ?? throw new ParametroInvalido('El valor no es JSON válido.'),
            default => (string) $v,
        };
    }

    private function alcance(array $d): array
    {
        return match ($d['alcance'] ?? 'global') {
            'fundo' => ['fundo' => (int) $d['fundo_id']],
            'destino' => ['destino' => (int) $d['destino_id']],
            'ruta' => ['ruta' => (int) $d['ruta_id']],
            default => [],
        };
    }

    private function formatear(mixed $v, Definicion $r): string
    {
        $texto = match (true) {
            is_bool($v) => $v ? 'Sí' : 'No',
            is_array($v) => json_encode($v, JSON_UNESCAPED_UNICODE),
            default => (string) $v,
        };

        return $r->unidad && ! is_array($v) && ! is_bool($v) ? "{$texto} {$r->unidad}" : $texto;
    }

    /** @return list<string> «PROCOM: 40 min», «PRC → SAFCO: 15 min», … */
    private function especificos(Definicion $r): array
    {
        return DB::table('config.parametros as p')
            ->leftJoin('transporte.fundos as f', 'f.id', '=', 'p.fundo_id')
            ->leftJoin('transporte.destinos as d', 'd.id', '=', 'p.destino_id')
            ->leftJoin('transporte.rutas as r', 'r.id', '=', 'p.ruta_id')
            ->leftJoin('transporte.fundos as rf', 'rf.id', '=', 'r.fundo_id')
            ->leftJoin('transporte.destinos as rd', 'rd.id', '=', 'r.destino_id')
            ->where('p.clave', $r->clave)->whereRaw('num_nonnulls(p.fundo_id, p.destino_id, p.ruta_id) = 1')
            ->get(['p.valor', 'f.codigo as fundo', 'd.codigo as destino', 'rf.codigo as rfundo', 'rd.codigo as rdestino'])
            ->map(fn ($p) => ($p->fundo ?? $p->destino ?? "{$p->rfundo} → {$p->rdestino}").': '
                .$this->formatear(json_decode($p->valor, true), $r))
            ->all();
    }
}
