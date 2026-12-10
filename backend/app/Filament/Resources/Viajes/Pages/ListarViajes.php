<?php

namespace App\Filament\Resources\Viajes\Pages;

use App\Dominio\Auditoria\Auditor;
use App\Dominio\Viajes\DatosViaje;
use App\Filament\Resources\Viajes\ViajeResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Monitor de viajes (CA-M01, CA-M02): pestañas por estado con conteos de los fundos visibles y exportación CSV del
 * resultado filtrado (auditada: lleva nombres de conductores).
 */
class ListarViajes extends ListRecords
{
    protected static string $resource = ViajeResource::class;

    /** Tope de filas por exportación: evita volcar la base entera desde el panel. */
    public const MAX_EXPORTAR = 50_000;

    public function getTabs(): array
    {
        $conteos = $this->conteos();
        $tabs = ['todos' => Tab::make('Todos')->badge(array_sum($conteos))];
        foreach (DatosViaje::ESTADOS as $estado => $nombre) {
            $tabs[$estado] = Tab::make($nombre)->badge($conteos[$estado] ?? 0)
                ->modifyQueryUsing(fn (Builder $query) => $query->where('estado', $estado));
        }

        return $tabs;
    }

    /** @return array<string,int> viajes por estado (una consulta por petición) */
    /** Conteos de los fundos visibles, sin los filtros de la tabla (las pestañas dan el panorama del día). */
    private function conteos(): array
    {
        return once(fn () => DB::table('transporte.viajes')->whereIn('fundo_id', ViajeResource::fundosVisibles())
            ->groupBy('estado')->selectRaw('estado, count(*) AS n')->pluck('n', 'estado')->map(fn ($n) => (int) $n)->all());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportar')->label('Exportar CSV')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->visible(fn () => self::fundosExportables() !== [])
                ->action(fn () => $this->exportar()),
        ];
    }

    /** B9 (QA 3.8): exportar exige `panel.monitor` sobre el fundo, además de poder ver sus viajes. @return list<int> */
    public static function fundosExportables(): array
    {
        return array_values(array_intersect(ViajeResource::fundosVisibles(), ViajeResource::fundosCon('panel.monitor')));
    }

    protected function exportar(): StreamedResponse
    {
        $fundos = self::fundosExportables();
        abort_if($fundos === [], 403);
        // los filtros y la pestaña se aplican en una subconsulta: así sus columnas no chocan con las de los JOIN
        $ids = $this->getFilteredSortedTableQuery()->toBase()->reorder()->select('transporte.viajes.id')
            ->whereIn('transporte.viajes.fundo_id', $fundos);
        $query = DB::table('transporte.viajes as v')->whereIn('v.id', $ids)
            ->join('transporte.fundos as f', 'f.id', '=', 'v.fundo_id')
            ->join('transporte.destinos as d', 'd.id', '=', 'v.destino_id')
            ->join('transporte.vehiculos as ve', 've.id', '=', 'v.vehiculo_id')
            ->join('transporte.conductores as c', 'c.id', '=', 'v.conductor_id')
            ->orderByDesc('v.fecha_salida')->limit(self::MAX_EXPORTAR)
            ->select(['v.codigo', 'f.codigo as fundo', 'd.codigo as destino', 've.placa_display as placa', 'c.nombre as conductor',
                'v.fecha_salida', 'v.llegada_en', 'v.tiempo_traslado_min', 'v.estado', 'v.total_jabas', 'v.total_parihuelas',
                'v.regularizado']);
        $filas = min(self::MAX_EXPORTAR, DB::table('transporte.viajes')->whereIn('id', $ids)->count());
        app(Auditor::class)->registrar('viajes.exportar', 'viaje', '*', null,
            ['filas' => $filas, 'pestana' => $this->activeTab, 'filtros' => $this->tableFilters],
            (int) auth()->user()->persona_id, 'panel', request()->ip());

        $nombre = 'viajes-'.now('America/Lima')->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");   // BOM: Excel abre bien las tildes
            fputcsv($out, ['Código', 'Fundo', 'Destino', 'Placa', 'Conductor', 'Salida', 'Llegada', 'Traslado (min)',
                'Estado', 'Jabas', 'Parihuelas', 'Regularizado'], ';');
            $hora = fn ($t) => $t === null ? '' : \Carbon\CarbonImmutable::parse($t)->setTimezone('America/Lima')->format('d/m/Y H:i');
            foreach ($query->cursor() as $v) {
                fputcsv($out, array_map([self::class, 'celda'], [$v->codigo, $v->fundo, $v->destino, $v->placa, $v->conductor,
                    $hora($v->fecha_salida), $hora($v->llegada_en), $v->tiempo_traslado_min,
                    DatosViaje::ESTADOS[$v->estado] ?? $v->estado, $v->total_jabas, $v->total_parihuelas,
                    $v->regularizado ? 'Sí' : 'No']), ';');
            }
            fclose($out);
        }, $nombre, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Evita la inyección de fórmulas al abrir el CSV en Excel. */
    public static function celda(mixed $v): string
    {
        $t = (string) $v;

        return $t !== '' && in_array($t[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$t : $t;
    }
}
