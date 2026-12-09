<?php

namespace App\Filament\Resources\Plantillas\Pages;

use App\Dominio\Plantillas\ServicioPlantillas;
use App\Filament\Concerns\Servicio;
use App\Filament\Opciones;
use App\Filament\Resources\Plantillas\PlantillaResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/** Editor de una plantilla: guardar borrador, publicar y enviar prueba. Abre siempre la última versión. */
class EditarPlantilla extends EditRecord
{
    protected static string $resource = PlantillaResource::class;

    private function servicio(): ServicioPlantillas
    {
        return app(ServicioPlantillas::class);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $v = $this->servicio()->ultimaVersion((int) $this->record->getKey());

        return ['cuerpo' => $v->cuerpo ?? '', 'fragmento_lote' => $v->fragmento_lote ?? null, 'nota' => null, 'muestra' => 'ejemplo'];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        PlantillaResource::conErrores(fn () => $this->servicio()->guardarBorrador((int) $record->getKey(), (string) $data['cuerpo'],
            $data['fragmento_lote'] ?? null, $data['nota'] ?? null, Servicio::actor(), 'panel', Servicio::ip()), 'cuerpo');

        return $record;
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Guardar borrador')
            ->visible(fn () => PlantillaResource::puede('panel.plantillas.editar'));
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Borrador guardado';
    }

    protected function getRedirectUrl(): ?string
    {
        return PlantillaResource::getUrl('edit', ['record' => $this->record]);   // recarga la lista de versiones
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publicar')->label('Publicar')->icon(Heroicon::OutlinedRocketLaunch)->color('success')
                ->visible(fn () => PlantillaResource::puede('panel.plantillas.publicar'))
                ->requiresConfirmation()
                ->modalDescription('Los mensajes nuevos usarán esta versión. Si cambiaste el texto, primero se guarda como borrador.')
                ->action(fn () => $this->publicar()),
            Action::make('prueba')->label('Enviar prueba')->icon(Heroicon::OutlinedPaperAirplane)->color('gray')
                ->visible(fn () => PlantillaResource::puede('panel.plantillas.prueba'))
                ->modalDescription('Se envía la última versión guardada, con datos de ejemplo, solo a una persona de prueba. '
                    .'Pasa por la cola: en modo dry_run queda «simulado» y no sale ningún WhatsApp.')
                ->schema([
                    Select::make('persona_id')->label('Persona de prueba')->options(fn () => Opciones::personasDePrueba())->required(),
                ])
                ->action(function (array $data): void {
                    $version = $this->servicio()->ultimaVersion((int) $this->record->getKey());
                    PlantillaResource::conErrores(fn () => $this->servicio()->enviarPrueba((int) $version?->id, (int) $data['persona_id'],
                        Servicio::actor(), Servicio::ip()));
                    Notification::make()->success()->title('Mensaje de prueba encolado')
                        ->body("Versión v{$version->version}. Revisa su estado en la cola de mensajes.")->send();
                }),
        ];
    }

    private function publicar(): void
    {
        $data = $this->form->getState();
        $id = (int) $this->record->getKey();
        $ultima = $this->servicio()->ultimaVersion($id);
        $fragmento = ($f = $data['fragmento_lote'] ?? null) === null || trim($f) === '' ? null : $f;
        $cambio = $ultima === null || $ultima->cuerpo !== $data['cuerpo'] || $ultima->fragmento_lote !== $fragmento;

        if (! $cambio && $ultima->estado !== 'borrador') {
            Notification::make()->warning()->title('No hay cambios para publicar')
                ->body("La versión v{$ultima->version} ya está {$ultima->estado}.")->send();

            return;
        }
        $versionId = $cambio
            ? PlantillaResource::conErrores(fn () => $this->servicio()->guardarBorrador($id, (string) $data['cuerpo'], $fragmento,
                $data['nota'] ?? null, Servicio::actor(), 'panel', Servicio::ip()), 'cuerpo')
            : (int) $ultima->id;
        PlantillaResource::conErrores(fn () => $this->servicio()->publicar($versionId, Servicio::actor(), 'panel', Servicio::ip()));

        Notification::make()->success()->title('Plantilla publicada')->body('Los mensajes nuevos usan esta versión.')->send();
        $this->redirect(PlantillaResource::getUrl('edit', ['record' => $this->record]));
    }
}
