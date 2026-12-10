<?php

namespace App\Filament\Resources\MensajesRecibidos\Pages;

use App\Filament\Resources\MensajesRecibidos\MensajeEntranteResource;
use Filament\Resources\Pages\ListRecords;

class ListarMensajesRecibidos extends ListRecords
{
    protected static string $resource = MensajeEntranteResource::class;
}
