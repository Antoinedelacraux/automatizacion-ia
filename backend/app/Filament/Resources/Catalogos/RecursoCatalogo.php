<?php

namespace App\Filament\Resources\Catalogos;

use App\Dominio\Catalogos\ServicioCatalogos;
use App\Filament\Concerns\ConPermiso;
use App\Filament\Concerns\Servicio;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Base de los catálogos (panel.catalogos). Alta y edición en ventana modal; se guardan con ServicioCatalogos
 * (normalización, unicidad, auditoría). No hay borrado: se desactiva.
 */
abstract class RecursoCatalogo extends Resource
{
    use ConPermiso;

    protected static string $permiso = 'panel.catalogos';

    /** Tipo en ServicioCatalogos::TABLAS */
    protected static string $tipoCatalogo;

    protected static string|UnitEnum|null $navigationGroup = 'Catálogos';

    public static function guardar(?Model $record, array $data): Model
    {
        $id = Servicio::ejecutar(fn () => app(ServicioCatalogos::class)
            ->guardar(static::$tipoCatalogo, $record?->getKey(), $data, Servicio::actor(), Servicio::ip()));

        return static::getModel()::query()->findOrFail($id);
    }

    /** Columnas propias + «Activo», filtro por estado y edición con el servicio. */
    protected static function tabla(Table $table, array $columnas): Table
    {
        return $table
            ->columns([...$columnas, IconColumn::make('activo')->label('Activo')->boolean()])
            ->filters([TernaryFilter::make('activo')->label('Activo')->default(true)])
            ->recordActions([
                EditAction::make()->using(fn (Model $record, array $data) => static::guardar($record, $data)),
            ])
            ->toolbarActions([]);
    }
}
