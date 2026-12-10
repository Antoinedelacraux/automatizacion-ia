<?php

namespace App\Filament\Resources\Mensajes\Pages;

use App\Filament\Resources\Mensajes\MensajeSalidaResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Pestañas de la cola por estado con conteos (CA-M03). */
class ListarMensajes extends ListRecords
{
    protected static string $resource = MensajeSalidaResource::class;

    private const PESTANAS = [
        'pendientes' => ['Pendientes', ['pendiente', 'enviando']],
        'reintentar' => ['Por reintentar', ['reintentar']],
        'enviados' => ['Enviados', ['enviado']],
        'simulados' => ['Simulados', ['simulado']],
        'fallidos' => ['Fallidos', ['fallido']],
        'inciertos' => ['Inciertos', ['incierto']],
        'cancelados' => ['Cancelados', ['cancelado']],
    ];

    public function getTabs(): array
    {
        $conteos = once(fn () => DB::table('notif.mensajes_salida')->groupBy('estado')
            ->selectRaw('estado, count(*) AS n')->pluck('n', 'estado')->map(fn ($n) => (int) $n)->all());
        $tabs = ['todos' => Tab::make('Todos')->badge(array_sum($conteos))];
        foreach (self::PESTANAS as $clave => [$nombre, $estados]) {
            $n = array_sum(array_intersect_key($conteos, array_flip($estados)));
            $tabs[$clave] = Tab::make($nombre)->badge($n)
                ->badgeColor(in_array($clave, ['fallidos', 'inciertos'], true) && $n > 0 ? 'danger' : 'gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('estado', $estados));
        }

        return $tabs;
    }
}
