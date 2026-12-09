<?php

namespace App\Filament\Resources\Plantillas\RelationManagers;

use App\Dominio\Plantillas\ServicioPlantillas;
use App\Filament\Concerns\Servicio;
use App\Filament\Resources\Plantillas\PlantillaResource;
use App\Models\PlantillaVersion;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/** Historial de versiones (autor, fecha, nota) con publicar y restaurar (CA-T03, CA-T04). */
class VersionesRelationManager extends RelationManager
{
    protected static string $relationship = 'versiones';

    protected static ?string $title = 'Versiones';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('version')->label('Versión')->formatStateUsing(fn ($state) => "v{$state}")->sortable(),
                TextColumn::make('estado')->label('Estado')->badge()
                    ->color(fn (string $state) => ['publicada' => 'success', 'borrador' => 'warning'][$state] ?? 'gray'),
                TextColumn::make('nota')->label('Nota')->placeholder('—')->wrap(),
                TextColumn::make('autor.nombre')->label('Autor')->placeholder('Sistema'),
                TextColumn::make('created_at')->label('Fecha')->dateTime('d/m/Y H:i', 'America/Lima')->sortable(),
            ])
            ->defaultSort('version', 'desc')
            ->recordActions([
                Action::make('ver')->label('Ver')->icon(Heroicon::OutlinedEye)->color('gray')
                    ->modalHeading(fn (PlantillaVersion $record) => "Versión v{$record->version}")
                    ->modalSubmitAction(false)->modalCancelActionLabel('Cerrar')
                    ->modalContent(fn (PlantillaVersion $record) => new HtmlString(
                        '<div style="white-space: pre-wrap; font-family: ui-monospace, monospace;" class="text-sm">'.e($record->cuerpo)
                        .($record->fragmento_lote ? "\n\n— Fragmento de lote —\n".e($record->fragmento_lote) : '').'</div>')),
                Action::make('publicar')->label('Publicar')->icon(Heroicon::OutlinedRocketLaunch)->color('success')
                    ->visible(fn (PlantillaVersion $record) => $record->estado === 'borrador' && PlantillaResource::puede('panel.plantillas.publicar'))
                    ->requiresConfirmation()->modalDescription('Los mensajes nuevos usarán esta versión.')
                    ->action(function (PlantillaVersion $record): void {
                        PlantillaResource::conErrores(fn () => app(ServicioPlantillas::class)->publicar((int) $record->id, Servicio::actor(), 'panel', Servicio::ip()));
                        Notification::make()->success()->title("Versión v{$record->version} publicada")->send();
                        $this->redirect(PlantillaResource::getUrl('edit', ['record' => $this->getOwnerRecord()]));
                    }),
                Action::make('restaurar')->label('Restaurar')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                    ->visible(fn (PlantillaVersion $record) => $record->estado === 'archivada' && PlantillaResource::puede('panel.plantillas.publicar'))
                    ->requiresConfirmation()->modalDescription('Crea un borrador nuevo con el contenido de esta versión; luego puedes publicarlo.')
                    ->action(function (PlantillaVersion $record): void {
                        PlantillaResource::conErrores(fn () => app(ServicioPlantillas::class)->restaurar((int) $record->id, Servicio::actor(), 'panel', Servicio::ip()));
                        Notification::make()->success()->title("Versión v{$record->version} restaurada como borrador")->send();
                        $this->redirect(PlantillaResource::getUrl('edit', ['record' => $this->getOwnerRecord()]));
                    }),
            ])
            ->headerActions([])
            ->toolbarActions([]);
    }
}
