<?php

namespace App\Filament\Resources\Viajes\RelationManagers;

use App\Filament\Resources\Viajes\ViajeResource;
use App\Models\Viaje;
use App\Models\ViajeLote;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

/** Lotes vigentes del viaje: editar, agregar y eliminar con las reglas de RN-3 (sin negativos, nunca sin lotes). */
class LotesRelationManager extends RelationManager
{
    protected static string $relationship = 'lotes';

    protected static ?string $title = 'Lotes';

    public function isReadOnly(): bool
    {
        return false;
    }

    private function editable(): bool
    {
        /** @var Viaje $v */
        $v = $this->getOwnerRecord();

        return $v->estado !== 'CANCELADO' && ViajeResource::puede('viaje.corregir', $v);
    }

    /** @return array<int, string> */
    private static function variedades(?int $actual = null): array
    {
        return DB::table('transporte.variedades')->where(fn ($q) => $q->where('activo', true)->orWhere('id', $actual))
            ->orderBy('nombre')->pluck('nombre', 'id')->all();
    }

    private static function campos(?int $variedadActual = null): array
    {
        return [
            TextInput::make('lote_codigo')->label('Lote')->required()->maxLength(20),
            Select::make('variedad_id')->label('Variedad')->options(fn () => self::variedades($variedadActual))->required(),
            TextInput::make('jabas')->label('Jabas')->integer()->minValue(0)->required(),
            TextInput::make('parihuelas')->label('Parihuelas')->integer()->minValue(0)->required(),
            Textarea::make('nota')->label('Motivo de la corrección')->required()->minLength(5)->maxLength(300),
            Hidden::make('version'),   // M2 (QA 3.6): si el viaje cambió mientras la ventana estaba abierta, conflicto
        ];
    }

    private function version(): int
    {
        return (int) $this->getOwnerRecord()->version;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('orden')->label('#'),
                TextColumn::make('lote_codigo')->label('Lote'),
                TextColumn::make('variedad.nombre')->label('Variedad'),
                TextColumn::make('jabas')->label('Jabas')->numeric(),
                TextColumn::make('parihuelas')->label('Parihuelas')->numeric(),
            ])
            ->paginated(false)
            ->headerActions([
                Action::make('agregar')->label('Agregar lote')->icon(Heroicon::OutlinedPlus)
                    ->visible(fn () => $this->editable())
                    ->fillForm(fn () => ['version' => $this->version()])
                    ->schema(self::campos())
                    ->action(function (array $data): void {
                        $nuevo = ['lote' => $data['lote_codigo'],
                            'variedad' => (string) DB::table('transporte.variedades')->where('id', $data['variedad_id'])->value('nombre'),
                            'jabas' => (int) $data['jabas'], 'parihuelas' => (int) $data['parihuelas']];
                        ViajeResource::ejecutar($this->getOwnerRecord(), 'correccion_viaje',
                            [ViajeResource::op('agregar_lote', loteNuevo: $nuevo)], $data['nota'], (int) $data['version']);
                        $this->redirect(ViajeResource::getUrl('edit', ['record' => $this->getOwnerRecord()]));
                    }),
            ])
            ->recordActions([
                Action::make('editar')->label('Editar')->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn () => $this->editable())
                    ->fillForm(fn (ViajeLote $record) => $record->only(['lote_codigo', 'variedad_id', 'jabas', 'parihuelas']) + ['nota' => null, 'version' => $this->version()])
                    ->schema(fn (ViajeLote $record) => self::campos((int) $record->variedad_id))
                    ->action(function (ViajeLote $record, array $data): void {
                        $ops = [];
                        $op = fn (string $campo, string $valor) => ViajeResource::op('fijar_campo_lote', $campo, $valor, (int) $record->id);
                        if (trim((string) $data['lote_codigo']) !== $record->lote_codigo) {
                            $ops[] = $op('lote', (string) $data['lote_codigo']);
                        }
                        if ((int) $data['variedad_id'] !== (int) $record->variedad_id) {
                            $ops[] = $op('variedad', (string) DB::table('transporte.variedades')->where('id', $data['variedad_id'])->value('nombre'));
                        }
                        foreach (['jabas', 'parihuelas'] as $c) {
                            if ((int) $data[$c] !== (int) $record->{$c}) {
                                $ops[] = $op($c, (string) (int) $data[$c]);
                            }
                        }
                        if ($ops === []) {
                            return;
                        }
                        ViajeResource::ejecutar($this->getOwnerRecord(), 'correccion_viaje', $ops, $data['nota'], (int) $data['version']);
                        $this->redirect(ViajeResource::getUrl('edit', ['record' => $this->getOwnerRecord()]));
                    }),
                Action::make('eliminar')->label('Eliminar')->icon(Heroicon::OutlinedTrash)->color('danger')
                    ->visible(fn () => $this->editable())
                    ->requiresConfirmation()
                    ->modalDescription('El lote deja de contar en los totales; queda en el historial. Un viaje no puede quedarse sin lotes.')
                    ->fillForm(fn () => ['version' => $this->version()])
                    ->schema([Textarea::make('nota')->label('Motivo')->required()->minLength(5)->maxLength(300), Hidden::make('version')])
                    ->action(function (ViajeLote $record, array $data): void {
                        ViajeResource::ejecutar($this->getOwnerRecord(), 'correccion_viaje',
                            [ViajeResource::op('eliminar_lote', loteId: (int) $record->id)], $data['nota'], (int) $data['version']);
                        $this->redirect(ViajeResource::getUrl('edit', ['record' => $this->getOwnerRecord()]));
                    }),
            ])
            ->toolbarActions([]);
    }
}
