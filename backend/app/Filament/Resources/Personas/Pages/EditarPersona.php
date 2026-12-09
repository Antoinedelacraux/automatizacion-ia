<?php

namespace App\Filament\Resources\Personas\Pages;

use App\Dominio\Personas\ServicioPersonas;
use App\Filament\Concerns\Servicio;
use App\Filament\Resources\Personas\PersonaResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditarPersona extends EditRecord
{
    protected static string $resource = PersonaResource::class;

    protected function getHeaderActions(): array
    {
        return [];   // sin borrado: se desactiva
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return array_merge($data, app(ServicioPersonas::class)->instantanea((int) $this->record->getKey()) ?? []);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        Servicio::ejecutar(fn () => app(ServicioPersonas::class)
            ->guardar((int) $record->getKey(), $data, Servicio::actor(), Servicio::ip()), 'data');

        return $record->refresh();
    }
}
