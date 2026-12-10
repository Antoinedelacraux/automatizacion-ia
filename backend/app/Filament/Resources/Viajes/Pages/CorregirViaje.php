<?php

namespace App\Filament\Resources\Viajes\Pages;

use App\Dominio\DatosInvalidos;
use App\Dominio\Llegadas\ServicioLlegadas;
use App\Dominio\Operaciones\ResolutorViaje;
use App\Dominio\Texto\Normalizador;
use App\Filament\Resources\Viajes\ViajeResource;
use App\Models\Viaje;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Corrección de un viaje desde el panel (CA-N15): compara el formulario con el viaje y envía solo lo que cambió como
 * operaciones a ServicioOperaciones (versión del formulario como base: si otro cambió el viaje, conflicto).
 */
class CorregirViaje extends EditRecord
{
    protected static string $resource = ViajeResource::class;

    public function getTitle(): string
    {
        return "Viaje {$this->record->codigo}";
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $v = $this->record;

        return [
            'placa' => $v->vehiculo?->placa_display ?? $v->placa_informada,
            'conductor' => $v->conductor_informado, 'licencia' => $v->licencia_informada, 'marca' => $v->marca_informada,
            'fundo_id' => $v->fundo_id, 'destino_id' => $v->destino_id,
            'fecha_salida' => CarbonImmutable::parse($v->getRawOriginal('fecha_salida'))->setTimezone('America/Lima')->format('Y-m-d H:i:s'),
            'ganchos' => (int) $v->ganchos, 'cobertores' => (int) $v->cobertores, 'version' => (int) $v->version, 'nota' => null,
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Viaje $record */
        $ops = $this->operaciones($record, $data);
        if ($ops === []) {
            Notification::make()->warning()->title('No hay cambios')->send();
            throw new Halt;
        }
        ViajeResource::ejecutar($record, 'correccion_viaje', $ops, (string) $data['nota'], (int) $data['version'], 'data');

        return $record;
    }

    /** Solo los campos que cambiaron, en el vocabulario de operaciones (schema v2). */
    private function operaciones(Viaje $v, array $d): array
    {
        $ops = [];
        $op = fn (string $campo, ?string $valor) => ViajeResource::op('fijar_campo', $campo, $valor);
        if (Normalizador::placa((string) $d['placa']) !== Normalizador::placa((string) ($v->vehiculo?->placa ?? $v->placa_informada))) {
            $ops[] = $op('placa', $d['placa']);
        }
        if (trim((string) $d['conductor']) !== (string) $v->conductor_informado) {
            $ops[] = ['solo_nombre' => true] + $op('conductor', $d['conductor']);
        }
        if (Normalizador::licencia((string) $d['licencia']) !== (string) $v->licencia_informada && trim((string) $d['licencia']) !== '') {
            $ops[] = $op('licencia', $d['licencia']);
        }
        if (Normalizador::clave((string) $d['marca']) !== Normalizador::clave((string) $v->marca_informada) && trim((string) $d['marca']) !== '') {
            $ops[] = $op('marca', $d['marca']);
        }
        foreach (['fundo' => 'transporte.fundos', 'destino' => 'transporte.destinos'] as $campo => $tabla) {
            if ((int) $d["{$campo}_id"] !== (int) $v->{"{$campo}_id"}) {
                $ops[] = $op($campo, (string) DB::table($tabla)->where('id', $d["{$campo}_id"])->value('codigo'));
            }
        }
        $antes = CarbonImmutable::parse($v->getRawOriginal('fecha_salida'))->setTimezone('America/Lima');
        $nueva = CarbonImmutable::parse($d['fecha_salida'], 'America/Lima');
        if ($nueva->format('Y-m-d') !== $antes->format('Y-m-d')) {
            $ops[] = $op('fecha_salida', $nueva->format('d/m/Y'));
        }
        if ($nueva->format('H:i') !== $antes->format('H:i')) {
            $ops[] = $op('hora_salida', $nueva->format('H:i'));
        }
        foreach (['ganchos', 'cobertores'] as $campo) {
            if ((int) $d[$campo] !== (int) $v->{$campo}) {
                $ops[] = $op($campo, (string) (int) $d[$campo]);
            }
        }

        return $ops;
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Aplicar corrección')
            ->visible(fn () => $this->record->estado !== 'CANCELADO' && ViajeResource::puede('viaje.corregir', $this->record));
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return null;   // la notificación la da ViajeResource::ejecutar con el detalle
    }

    protected function getRedirectUrl(): ?string
    {
        return ViajeResource::getUrl('edit', ['record' => $this->record]);   // recarga versión, lotes e historial
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('cancelar')->label('Cancelar viaje')->icon(Heroicon::OutlinedXCircle)->color('danger')
                ->visible(fn () => in_array($this->record->estado, ResolutorViaje::ABIERTOS, true)
                    && ViajeResource::puede('viaje.cancelar', $this->record))
                ->requiresConfirmation()
                ->modalDescription('El viaje pasa a CANCELADO, sale del seguimiento y se avisa a los suscriptores (RN-3.15).')
                ->fillForm(fn () => ['version' => (int) $this->record->version])
                ->schema([Textarea::make('motivo')->label('Motivo')->required()->minLength(5)->maxLength(300), Hidden::make('version')])
                ->action(function (array $data): void {
                    ViajeResource::ejecutar($this->record, 'cancelar_viaje',
                        [ViajeResource::op('cancelar_viaje', motivo: $data['motivo'])], $data['motivo'], (int) $data['version']);
                    $this->redirect(ViajeResource::getUrl('edit', ['record' => $this->record]));
                }),
            $this->regularizar(),
        ];
    }

    /**
     * RN-7: regularización de un viaje cerrado automáticamente, con una foto tardía o sin asignar del conductor
     * (hora de envío, no confiable salvo hora comprobada) o, sin foto, con la hora comprobada y el motivo (CA-L09).
     */
    private function regularizar(): Action
    {
        $llegadas = app(ServicioLlegadas::class);
        $evidencias = function () use ($llegadas): array {
            $v = DB::table('transporte.viajes')->where('id', $this->record->id)->first();
            $opciones = [];
            foreach ($llegadas->evidenciasParaRegularizar($v) as $e) {
                $opciones[$e->id] = 'Foto enviada el '.CarbonImmutable::parse($e->enviado_en)->setTimezone('America/Lima')->format('d/m/Y H:i')
                    .($e->estado === 'tardia' ? ' (tardía)' : ' (sin asignar)');
            }

            return $opciones;
        };

        return Action::make('regularizar')->label('Regularizar llegada')->icon(Heroicon::OutlinedCheckBadge)->color('warning')
            ->visible(fn () => $this->record->estado === 'CERRADO_AUTOMATICAMENTE' && ViajeResource::puede('viaje.regularizar', $this->record))
            ->modalDescription('El viaje pasa a LLEGADA CONFIRMADA marcado como regularizado. Con foto, la hora es la de envío y queda como no confiable salvo que indiques una hora comprobada (RN-7).')
            ->schema(fn () => [
                Radio::make('evidencia_id')->label('Foto de llegada')->options($evidencias())
                    ->descriptions(collect($evidencias())->map(fn ($t, $id) => new \Illuminate\Support\HtmlString(
                        '<a class="underline" target="_blank" rel="noopener" href="'.e(route('evidencia.ver', ['evidencia' => $id, 'viaje' => $this->record->id])).'">Ver foto</a>'))->all())
                    ->helperText($evidencias() === [] ? 'No hay fotos tardías ni sin asignar del conductor: indica la hora comprobada.' : null),
                DateTimePicker::make('hora')->label('Hora de llegada comprobada (opcional con foto)')->seconds(false)
                    ->timezone('America/Lima'),
                Textarea::make('motivo')->label('Motivo')->required()->minLength(5)->maxLength(300),
            ])
            ->action(function (array $data) use ($llegadas): void {
                try {
                    $llegadas->regularizar((string) $this->record->id, $data['evidencia_id'] ?? null,
                        empty($data['hora']) ? null : CarbonImmutable::parse($data['hora'], 'America/Lima'),
                        (string) $data['motivo'], (int) auth()->user()->persona_id, request()->ip());
                } catch (DatosInvalidos $e) {
                    Notification::make()->title('No se pudo regularizar')->body(implode(' ', $e->errores))->danger()->send();

                    throw new Halt;
                }
                Notification::make()->title('Llegada regularizada')->success()->send();
                $this->redirect(ViajeResource::getUrl('edit', ['record' => $this->record]));
            });
    }
}
