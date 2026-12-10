<?php

namespace App\Filament\Widgets;

use App\Dominio\Reportes\ServicioMonitor;
use App\Filament\Pages\ConsumoIA;
use App\Filament\Pages\Sistema;
use App\Filament\Resources\Mensajes\MensajeSalidaResource;
use App\Filament\Resources\Viajes\ViajeResource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Tarjetas de Inicio (panel-admin §2): cada una solo si el usuario puede ver la pantalla de detalle. */
class ResumenOperacion extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        return ViajeResource::canViewAny() || MensajeSalidaResource::canViewAny() || ConsumoIA::canAccess();
    }

    protected function getStats(): array
    {
        $m = app(ServicioMonitor::class);
        $stats = [];
        if (ViajeResource::canViewAny()) {
            $v = $m->inicio(ViajeResource::fundosVisibles());
            $url = fn (string $tab) => ViajeResource::getUrl('index', ['activeTab' => $tab]);
            $stats[] = Stat::make('En tránsito', $v['en_transito'])->url($url('EN_TRANSITO'));
            $stats[] = Stat::make('Pendientes de foto', $v['pendientes'])->url($url('LLEGADA_PENDIENTE'))
                ->color($v['pendientes'] > 0 ? 'warning' : 'gray');
            $stats[] = Stat::make('Llegadas hoy', $v['llegadas_hoy'])->color('success');
            $stats[] = Stat::make('Cerrados sin llegada hoy', $v['cerrados_hoy'])->url($url('CERRADO_AUTOMATICAMENTE'))
                ->color($v['cerrados_hoy'] > 0 ? 'danger' : 'gray');
        }
        if (MensajeSalidaResource::canViewAny()) {
            $n = $m->colaConProblemas();
            $stats[] = Stat::make('Mensajes con error', $n)->description('Fallidos o inciertos')
                ->url(MensajeSalidaResource::getUrl('index', ['activeTab' => $n > 0 ? 'fallidos' : 'todos']))
                ->color($n > 0 ? 'danger' : 'gray');
        }
        if (ConsumoIA::canAccess()) {
            $ia = $m->gastoMes();
            $stats[] = Stat::make('Gasto de IA del mes', 'USD '.number_format($ia['costo_usd'], 2))
                ->description($ia['uso_pct'] === null ? 'Sin tope' : "{$ia['uso_pct']} % del tope")
                ->url(ConsumoIA::getUrl())->color(($ia['uso_pct'] ?? 0) >= 80 ? 'warning' : 'gray');
        }
        if (Sistema::canAccess()) {
            // sin sondeos HTTP en Inicio (se refresca cada minuto): basta saber si las tareas programadas corren
            $activo = $m->programadorActivo();
            $stats[] = Stat::make('Tareas programadas', $activo ? 'Al día' : 'Detenidas')
                ->description($activo ? 'Seguimiento en los últimos 15 min' : 'Revisa n8n en Sistema')
                ->url(Sistema::getUrl())->color($activo ? 'success' : 'danger');
        }

        return $stats;
    }
}
