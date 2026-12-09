<?php

namespace App\Filament\Resources\Personas\Pages;

use App\Dominio\Personas\ServicioPersonas;
use App\Filament\Concerns\Servicio;
use App\Filament\Resources\Personas\PersonaResource;
use App\Models\Persona;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CrearPersona extends CreateRecord
{
    protected static string $resource = PersonaResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $id = Servicio::ejecutar(fn () => app(ServicioPersonas::class)
            ->guardar(null, $data, Servicio::actor(), Servicio::ip()), 'data');

        return Persona::query()->findOrFail($id);
    }
}
