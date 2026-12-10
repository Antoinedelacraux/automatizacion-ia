<?php

namespace App\Filament\Resources\Viajes\Pages;

use App\Dominio\Operaciones\ResolutorViaje;
use App\Dominio\Texto\Normalizador;
use App\Filament\Resources\Viajes\ViajeResource;
use App\Models\Viaje;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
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
        ];
    }
}
