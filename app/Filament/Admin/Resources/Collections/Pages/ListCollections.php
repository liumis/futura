<?php

namespace App\Filament\Admin\Resources\Collections\Pages;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Resources\Collections\CollectionResource;
use App\Filament\Admin\Resources\Pages\ListRecords;
use App\Models\Collection;
use App\Models\OriginCountry;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Support\Money;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;

class ListCollections extends ListRecords
{
    use HasDoubleClickCellEdit;

    protected static string $resource = CollectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return Collection::query()->with(['supplier', 'warehouse'])->find($key);
    }

    /**
     * @return array<string, array{label: string, form: mixed, fill: \Closure, save: \Closure}>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'supplier' => [
                'label' => 'Supplier',
                'form' => fn (): Select => Select::make('value')
                    ->label('Supplier')
                    ->options(fn (): array => Supplier::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false),
                'fill' => fn (Collection $record): ?int => $record->supplier_id !== null ? (int) $record->supplier_id : null,
                'save' => function (Collection $record, mixed $value): void {
                    $supplierId = (int) $this->doubleClickValidate($value, ['required', 'integer', 'exists:suppliers,id']);
                    $record->update(['supplier_id' => $supplierId]);
                },
            ],
            'warehouse' => [
                'label' => 'Warehouse',
                'form' => fn (): Select => Select::make('value')
                    ->label('Warehouse')
                    ->options(fn (): array => Warehouse::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false),
                'fill' => fn (Collection $record): ?int => $record->warehouse_id !== null ? (int) $record->warehouse_id : null,
                'save' => function (Collection $record, mixed $value): void {
                    $warehouseId = (int) $this->doubleClickValidate($value, ['required', 'integer', 'exists:warehouses,id']);
                    $record->update(['warehouse_id' => $warehouseId]);
                },
            ],
            'name' => [
                'label' => 'Name',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Name')
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Collection $record): string => (string) $record->name,
                'save' => function (Collection $record, mixed $value): void {
                    $name = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['name' => $name]);
                },
            ],
            'price' => [
                'label' => 'Price/m',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Price/m')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->prefix(Money::prefix())
                    ->required()
                    ->autofocus(),
                'fill' => fn (Collection $record): string => number_format((float) $record->price, 2, '.', ''),
                'save' => function (Collection $record, mixed $value): void {
                    $price = (float) $this->doubleClickValidate($value, ['required', 'numeric', 'min:0']);
                    $record->update(['price' => round($price, 2)]);
                },
            ],
            'cost' => [
                'label' => 'Cost/m',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Cost/m')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->prefix(Money::prefix())
                    ->required()
                    ->autofocus(),
                'fill' => fn (Collection $record): string => number_format((float) $record->cost, 2, '.', ''),
                'save' => function (Collection $record, mixed $value): void {
                    $cost = (float) $this->doubleClickValidate($value, ['required', 'numeric', 'min:0']);
                    $record->update(['cost' => round($cost, 2)]);
                },
            ],
            'country_of_origin' => [
                'label' => 'Country of origin',
                'form' => fn (): Select => Select::make('value')
                    ->label('Country of origin')
                    ->options(OriginCountry::options())
                    ->searchable()
                    ->preload()
                    ->native(false),
                'fill' => fn (Collection $record): ?string => filled($record->country_of_origin)
                    ? (string) $record->country_of_origin
                    : null,
                'save' => function (Collection $record, mixed $value): void {
                    $country = $this->doubleClickValidate($value, ['nullable', 'string', 'max:255']);
                    $record->update([
                        'country_of_origin' => filled($country) ? trim((string) $country) : null,
                    ]);
                },
            ],
            'warehouse_note' => [
                'label' => 'Warehouse note',
                'description' => 'Included in warehouse / fulfillment emails when this collection is ordered.',
                'form' => fn (): Textarea => Textarea::make('value')
                    ->label('Warehouse note')
                    ->rows(4)
                    ->maxLength(2000)
                    ->autofocus(),
                'fill' => fn (Collection $record): ?string => filled($record->warehouse_note)
                    ? (string) $record->warehouse_note
                    : null,
                'save' => function (Collection $record, mixed $value): void {
                    $note = $this->doubleClickValidate($value, ['nullable', 'string', 'max:2000']);
                    $record->update([
                        'warehouse_note' => filled($note) ? trim((string) $note) : null,
                    ]);
                },
            ],
        ];
    }
}
