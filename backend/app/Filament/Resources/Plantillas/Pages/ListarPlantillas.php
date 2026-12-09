<?php

namespace App\Filament\Resources\Plantillas\Pages;

use App\Dominio\Plantillas\ServicioPlantillas;
use App\Filament\Concerns\Servicio;
use App\Filament\Opciones;
use App\Filament\Resources\Plantillas\PlantillaResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListarPlantillas extends ListRecords
{
    protected static string $resource = PlantillaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('porRol')->label('Plantilla para un rol')->icon(Heroicon::OutlinedUserGroup)
                ->visible(fn () => PlantillaResource::puede('panel.plantillas.editar'))
                ->modalDescription('Las personas con ese rol recibirán esta plantilla; las demás, la general (CA-T05). Nace como borrador copiado de la general.')
                ->schema([
                    Select::make('tipo')->label('Notificación')->options(fn () => Opciones::tiposConPlantilla())->required()->searchable(),
                    Select::make('rol')->label('Rol')->options(fn () => Opciones::roles())->required(),
                ])
                ->action(function (array $data): void {
                    $id = PlantillaResource::conErrores(fn () => app(ServicioPlantillas::class)
                        ->crearParaRol($data['tipo'], $data['rol'], Servicio::actor(), Servicio::ip()));
                    $this->redirect(PlantillaResource::getUrl('edit', ['record' => $id]));
                }),
        ];
    }
}
