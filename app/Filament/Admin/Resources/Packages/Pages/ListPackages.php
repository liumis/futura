<?php

namespace App\Filament\Admin\Resources\Packages\Pages;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Resources\Packages\PackageResource;
use App\Models\Package;
use Filament\Actions;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Model;

class ListPackages extends ListRecords
{
    use HasDoubleClickCellEdit;

    protected static string $resource = PackageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return Package::query()->find($key);
    }

    /**
     * @return array<string, array{label: string, form: mixed, fill: \Closure, save: \Closure, can?: \Closure, description?: mixed}>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'name' => [
                'label' => 'Name',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Name')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (Package $record): ?string => $record->name,
                'save' => function (Package $record, mixed $value): void {
                    $name = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['name' => $name]);
                },
            ],
            'total_weight' => $this->weightField('Total weight', 'total_weight'),
            'plastic_weight' => $this->weightField('Plastic weight', 'plastic_weight'),
            'cardboard_i_weight' => $this->weightField('Cardboard I weight', 'cardboard_i_weight'),
            'cardboard_ii_weight' => $this->weightField('Cardboard II weight', 'cardboard_ii_weight'),
            'items_on_palette' => [
                'label' => 'Items on palette',
                'description' => 'Used for auto pallet count on orders (ceil(rolls ÷ this)).',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Items on palette')
                    ->required()
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->step(1),
                'fill' => fn (Package $record): ?string => $record->items_on_palette !== null
                    ? (string) (int) $record->items_on_palette
                    : null,
                'save' => function (Package $record, mixed $value): void {
                    $items = (int) $this->doubleClickValidate($value, ['required', 'integer', 'min:0']);
                    $record->update(['items_on_palette' => $items]);
                },
            ],
            'palette_weight' => $this->weightField('Palette weight', 'palette_weight'),
        ];
    }

    /**
     * @return array{label: string, form: \Closure(): TextInput, fill: \Closure(Package): ?string, save: \Closure(Package, mixed): void}
     */
    protected function weightField(string $label, string $attribute): array
    {
        return [
            'label' => $label,
            'form' => fn (): TextInput => TextInput::make('value')
                ->label($label)
                ->required()
                ->numeric()
                ->minValue(0)
                ->step(0.001)
                ->suffix('kg'),
            'fill' => fn (Package $record): ?string => $record->{$attribute} !== null
                ? number_format((float) $record->{$attribute}, 3, '.', '')
                : null,
            'save' => function (Package $record, mixed $value) use ($attribute): void {
                if (is_string($value)) {
                    $value = str_replace([' ', ','], ['', '.'], trim($value));
                }
                $weight = (float) $this->doubleClickValidate($value, ['required', 'numeric', 'min:0']);
                $record->update([$attribute => round($weight, 3)]);
            },
        ];
    }
}
