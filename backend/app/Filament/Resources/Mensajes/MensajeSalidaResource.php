<?php

namespace App\Filament\Resources\Mensajes;

use App\Dominio\Cola\MensajeNoEncontrado;
use App\Dominio\Cola\ServicioCola;
use App\Dominio\DatosInvalidos;
use App\Filament\Resources\Mensajes\Pages\ListarMensajes;
use App\Models\MensajeSalida;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * Mensajería (CA-M03): cola de salida por estado; reintentar o cancelar con `panel.cola` (auditado en ServicioCola).
 * Ver la cola exige `panel.cola` o `panel.monitor` con alcance global: los mensajes no son de un solo fundo.
 */
class MensajeSalidaResource extends Resource
{
    protected static ?string $model = MensajeSalida::class;

    protected static ?string $slug = 'mensajeria';

    protected static ?string $modelLabel = 'mensaje';

    protected static ?string $pluralModelLabel = 'mensajes enviados';

    protected static ?string $navigationLabel = 'Mensajería';

    protected static string|UnitEnum|null $navigationGroup = 'Monitoreo';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 1;

    public const ESTADOS = ['pendiente' => 'Pendiente', 'enviando' => 'Enviando', 'reintentar' => 'Por reintentar',
        'enviado' => 'Enviado', 'simulado' => 'Simulado', 'fallido' => 'Fallido', 'incierto' => 'Incierto',
        'cancelado' => 'Cancelado'];

    public static function canViewAny(): bool
    {
        $u = auth()->user();

        return $u !== null && $u->puede('panel.acceso') && ($u->puede('panel.cola') || $u->puede('panel.monitor'));
    }

    public static function puedeGestionar(): bool
    {
        return auth()->user()?->puede('panel.cola') ?? false;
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
        return parent::getEloquentQuery()->with('persona');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Creado')->dateTime('d/m/Y H:i', 'America/Lima')->sortable(),
                TextColumn::make('tipo_codigo')->label('Tipo')->badge()->color('gray'),
                TextColumn::make('persona.nombre')->label('Destinatario'),
                TextColumn::make('estado')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => self::ESTADOS[$state] ?? $state)
                    ->color(fn (string $state) => ['enviado' => 'success', 'simulado' => 'info', 'fallido' => 'danger',
                        'incierto' => 'warning', 'reintentar' => 'warning', 'cancelado' => 'gray'][$state] ?? 'primary'),
                TextColumn::make('intentos')->label('Intentos')
                    ->formatStateUsing(fn ($state, MensajeSalida $r) => "{$state}/{$r->max_intentos}"),
                TextColumn::make('programado_para')->label('Programado')->dateTime('d/m/Y H:i', 'America/Lima')->toggleable(),
                TextColumn::make('enviado_en')->label('Enviado')->dateTime('d/m/Y H:i', 'America/Lima')->placeholder('—'),
                TextColumn::make('ultimo_error')->label('Último error')->placeholder('—')->limit(50)->toggleable(),
                IconColumn::make('es_prueba')->label('Prueba')->boolean()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('referencia')->label('Referencia')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('tipo_codigo')->label('Tipo')
                    ->options(fn () => DB::table('notif.tipos')->orderBy('codigo')->pluck('nombre', 'codigo')->all()),
            ])
            ->recordActions([
                // M3 (QA 3.8): el texto lleva datos personales (licencia, nombres): solo con panel.cola y auditado
                Action::make('ver')->label('Ver')->icon(Heroicon::OutlinedEye)->color('gray')
                    ->visible(fn () => self::puedeGestionar())
                    ->modalHeading('Texto del mensaje')->modalSubmitAction(false)->modalCancelActionLabel('Cerrar')
                    ->modalContent(function (MensajeSalida $record) {
                        abort_unless(self::puedeGestionar(), 403);
                        app(\App\Dominio\Auditoria\Auditor::class)->registrar('mensaje.ver', 'mensaje_salida', (string) $record->id,
                            null, null, (int) auth()->user()->persona_id, 'panel', request()->ip());

                        return new \Illuminate\Support\HtmlString(
                            '<pre style="white-space:pre-wrap;font-family:inherit">'.e($record->cuerpo).'</pre>');
                    }),
                Action::make('reintentar')->label('Reintentar')->icon(Heroicon::OutlinedArrowPath)->color('warning')
                    ->visible(fn (MensajeSalida $record) => self::puedeGestionar() && in_array($record->estado, ServicioCola::REINTENTABLES, true))
                    ->requiresConfirmation()
                    ->modalDescription(fn (MensajeSalida $record) => ($record->estado === 'incierto'
                        ? 'Este mensaje pudo haberse entregado (no hubo respuesta del proveedor). Reintentarlo puede duplicarlo. '
                        : 'El mensaje vuelve a la cola. ')
                        .'Se creó '.$record->created_at?->diffForHumans().': revisa que su contenido siga vigente. '
                        .'El modo de envío y el horario vigentes se aplican.')
                    ->action(fn (MensajeSalida $record) => self::ejecutar(fn (ServicioCola $c, int $actor) => $c->reintentarManual((int) $record->id, $actor, request()->ip()), 'Mensaje devuelto a la cola')),
                Action::make('cancelar')->label('Cancelar')->icon(Heroicon::OutlinedXCircle)->color('danger')
                    ->visible(fn (MensajeSalida $record) => self::puedeGestionar() && in_array($record->estado, ServicioCola::CANCELABLES, true))
                    ->requiresConfirmation()->modalDescription('El mensaje no se enviará.')
                    ->action(fn (MensajeSalida $record) => self::ejecutar(fn (ServicioCola $c, int $actor) => $c->cancelarManual((int) $record->id, $actor, request()->ip()), 'Mensaje cancelado')),
            ])
            ->toolbarActions([]);
    }

    private static function ejecutar(\Closure $accion, string $exito): void
    {
        if (! self::puedeGestionar()) {
            abort(403);
        }
        try {
            $accion(app(ServicioCola::class), (int) auth()->user()->persona_id);
        } catch (DatosInvalidos|MensajeNoEncontrado $e) {
            Notification::make()->title('No se pudo aplicar')->body($e->getMessage())->danger()->send();

            throw new Halt;
        }
        Notification::make()->title($exito)->success()->send();
    }

    public static function getPages(): array
    {
        return ['index' => ListarMensajes::route('/')];
    }
}
