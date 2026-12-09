<?php

namespace App\Filament\Resources\Catalogos\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

/** Lista con alta y edición en ventana modal para cualquier catálogo. */
abstract class GestionCatalogo extends ManageRecords
{
    protected function getHeaderActions(): array
    {
        $recurso = static::getResource();

        return [
            CreateAction::make()->using(fn (array $data) => $recurso::guardar(null, $data)),
        ];
    }
}
