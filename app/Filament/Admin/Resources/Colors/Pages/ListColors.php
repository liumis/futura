<?php

namespace App\Filament\Admin\Resources\Colors\Pages;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Resources\Colors\ColorResource;
use App\Models\Color;
use App\Models\Collection;
use App\Services\ColorHexFromImage;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use App\Filament\Admin\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Model;

class ListColors extends ListRecords
{
    use HasDoubleClickCellEdit;

    protected static string $resource = ColorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('fillHexFromImages')
                ->label('Fill hex from images')
                ->icon('heroicon-o-swatch')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Fill real colors from swatch images?')
                ->modalDescription('Empty hex values will be estimated from each color’s image (center average). Existing hex values are left unchanged.')
                ->action(function (ColorHexFromImage $extractor): void {
                    $result = $extractor->fillAll(force: false);

                    Notification::make()
                        ->title('Real colors updated')
                        ->body("Updated {$result['updated']}. Skipped {$result['skipped']}. Missing image {$result['missing_image']}. Failed {$result['failed']}.")
                        ->success()
                        ->send();
                }),
            Actions\CreateAction::make(),
        ];
    }

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return Color::query()->with('collection')->find($key);
    }

    /**
     * @return array<string, array{label: string, form: mixed, fill: \Closure, save: \Closure, can?: \Closure, description?: mixed}>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'collection' => [
                'label' => 'Collection',
                'form' => fn (): Select => Select::make('value')
                    ->label('Collection')
                    ->options(fn (): array => Collection::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false),
                'fill' => fn (Color $record): int => (int) $record->collection_id,
                'save' => function (Color $record, mixed $value): void {
                    $collectionId = (int) $this->doubleClickValidate($value, ['required', 'integer', 'exists:collections,id']);
                    $record->update(['collection_id' => $collectionId]);
                },
            ],
            'color_name' => [
                'label' => 'Color name',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Color name')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (Color $record): string => (string) $record->color_name,
                'save' => function (Color $record, mixed $value): void {
                    $name = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['color_name' => $name]);
                },
            ],
            'color_code' => [
                'label' => 'Color code',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Color code')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (Color $record): string => (string) $record->color_code,
                'save' => function (Color $record, mixed $value): void {
                    $code = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['color_code' => $code]);
                },
            ],
            'recommended_stock' => [
                'label' => 'Recommended stock (m)',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Recommended stock (m)')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->required()
                    ->suffix('m'),
                'fill' => fn (Color $record): int => (int) ($record->recommended_stock ?? 0),
                'save' => function (Color $record, mixed $value): void {
                    $recommended = (int) $this->doubleClickValidate($value, ['required', 'integer', 'min:0']);
                    $record->update(['recommended_stock' => $recommended]);
                },
            ],
            'default_order' => [
                'label' => 'Default order (rolls)',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Default order (rolls)')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->required()
                    ->suffix('rolls'),
                'fill' => fn (Color $record): int => (int) ($record->default_order ?? 0),
                'save' => function (Color $record, mixed $value): void {
                    $defaultOrder = (int) $this->doubleClickValidate($value, ['required', 'integer', 'min:0']);
                    $record->update(['default_order' => $defaultOrder]);
                },
            ],
        ];
    }
}
