<?php

namespace App\Filament\Pages;

use App\Dominio\Reportes\ServicioMonitor;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Sistema (CA-M05): servicios, cola, última ejecución de cada tarea y errores recientes. `panel.monitor` global. */
class Sistema extends Page
{
    protected string $view = 'filament.pages.sistema';

    protected static ?string $title = 'Sistema';

    protected static ?string $slug = 'sistema';

    protected static string|UnitEnum|null $navigationGroup = 'Monitoreo';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static ?int $navigationSort = 4;

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return $u !== null && $u->puede('panel.acceso') && $u->puede('panel.monitor');
    }

    protected function getViewData(): array
    {
        return ['s' => app(ServicioMonitor::class)->sistema()];
    }
}
