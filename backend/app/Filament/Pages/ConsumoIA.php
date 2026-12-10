<?php

namespace App\Filament\Pages;

use App\Dominio\Reportes\ServicioMonitor;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** IA (CA-M04): gasto del día y del mes frente a los topes, llamadas, validez, caché e intenciones. `panel.ia`. */
class ConsumoIA extends Page
{
    protected string $view = 'filament.pages.consumo-ia';

    protected static ?string $title = 'Consumo de IA';

    protected static ?string $navigationLabel = 'IA';

    protected static ?string $slug = 'ia';

    protected static string|UnitEnum|null $navigationGroup = 'Monitoreo';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?int $navigationSort = 3;

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return $u !== null && $u->puede('panel.acceso') && $u->puede('panel.ia');
    }

    protected function getViewData(): array
    {
        return ['ia' => app(ServicioMonitor::class)->consumoIA()];
    }
}
