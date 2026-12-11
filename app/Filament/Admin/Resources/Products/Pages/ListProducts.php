<?php

namespace App\Filament\Admin\Resources\Products\Pages;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Resources\Products\ProductResource;
use App\Models\Color;
use App\Models\Collection;
use App\Models\Product;
use App\Services\ProductWeightExcelImporter;
use App\Support\UploadLimits;
use Filament\Actions;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use App\Filament\Admin\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class ListProducts extends ListRecords
{
    use HasDoubleClickCellEdit;

    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('importWeights')
                ->label('Import weights')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->modalHeading('Import product weights from Excel')
                ->modalDescription('Updates Weight / Tūta / Dėžė / Maišas by matching KODAS to product, alternative, or DSV code (Svoriai.xlsx format).')
                ->modalSubmitActionLabel('Import')
                ->form([
                    UploadLimits::apply(
                        FileUpload::make('file')
                            ->label('Excel file')
                            ->acceptedFileTypes([
                                '.xls',
                                '.xlsx',
                                'application/vnd.ms-excel',
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/octet-stream',
                            ])
                            ->disk('local')
                            ->directory('product-weight-imports')
                            ->visibility('private')
                            ->required(),
                        'Columns: KODAS, SVORIS, TŪTA, DĖŽĖ, MAIŠAS.',
                    ),
                ])
                ->action(function (array $data): void {
                    $relative = $data['file'] ?? null;
                    if (! is_string($relative) || $relative === '') {
                        Notification::make()->title('No file uploaded')->danger()->send();

                        return;
                    }

                    $path = Storage::disk('local')->path($relative);
                    try {
                        $stats = app(ProductWeightExcelImporter::class)->import($path);
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title('Weights were not imported')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    $body = $stats['updated'].' updated, '.$stats['unchanged'].' unchanged';
                    if ($stats['missing'] !== []) {
                        $sample = implode(', ', array_slice($stats['missing'], 0, 8));
                        $body .= '. Missing codes: '.$sample;
                        if (count($stats['missing']) > 8) {
                            $body .= ' (+'.(count($stats['missing']) - 8).' more)';
                        }
                    }

                    Notification::make()
                        ->title('Product weights imported')
                        ->body($body)
                        ->success()
                        ->send();
                }),
            Actions\CreateAction::make(),
        ];
    }

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return Product::query()->with(['color.collection'])->find($key);
    }

    /**
     * @return array<string, array{label: string, form: mixed, fill: \Closure, save: \Closure, can?: \Closure, description?: mixed}>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'collection' => [
                'label' => 'Collection',
                'description' => 'Updates the collection for every product that shares this color.',
                'can' => fn (Product $record): bool => $record->color !== null,
                'form' => fn (): Select => Select::make('value')
                    ->label('Collection')
                    ->options(fn (): array => Collection::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false),
                'fill' => function (Product $record): ?int {
                    $color = $record->color;

                    return $color instanceof Color ? (int) $color->collection_id : null;
                },
                'save' => function (Product $record, mixed $value): void {
                    $color = $record->color;
                    if (! $color instanceof Color) {
                        throw ValidationException::withMessages(['value' => 'This product has no color.']);
                    }

                    $collectionId = (int) $this->doubleClickValidate($value, ['required', 'integer', 'exists:collections,id']);
                    $color->update(['collection_id' => $collectionId]);
                },
            ],
            'color_name' => [
                'label' => 'Color name',
                'description' => 'Updates the color name for every product that shares this color.',
                'can' => fn (Product $record): bool => $record->color !== null,
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Color name')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (Product $record): ?string => $record->color?->color_name,
                'save' => function (Product $record, mixed $value): void {
                    $color = $record->color;
                    if ($color === null) {
                        throw ValidationException::withMessages(['value' => 'This product has no color.']);
                    }

                    $name = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $color->update(['color_name' => $name]);
                },
            ],
            'color_code' => [
                'label' => 'Color code',
                'description' => 'Updates the color code for every product that shares this color.',
                'can' => fn (Product $record): bool => $record->color !== null,
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Color code')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (Product $record): ?string => $record->color?->color_code,
                'save' => function (Product $record, mixed $value): void {
                    $color = $record->color;
                    if ($color === null) {
                        throw ValidationException::withMessages(['value' => 'This product has no color.']);
                    }

                    $code = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $color->update(['color_code' => $code]);
                },
            ],
            'name' => [
                'label' => 'Name / Size (m)',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Name / Size (m)')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (Product $record): ?string => $record->name,
                'save' => function (Product $record, mixed $value): void {
                    $name = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['name' => $name]);
                },
            ],
            'product_code' => [
                'label' => 'Product code',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Product code')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (Product $record): ?string => $record->product_code,
                'save' => function (Product $record, mixed $value): void {
                    $code = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['product_code' => $code]);
                },
            ],
            'cost' => [
                'label' => 'Price',
                'description' => 'Catalog / unit price stored on the product (Cost field). Double-click to edit.',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Price')
                    ->required()
                    ->rule(function () {
                        return function (string $attribute, mixed $value, \Closure $fail): void {
                            $normalized = is_string($value)
                                ? str_replace([' ', ','], ['', '.'], trim($value))
                                : $value;
                            if (! is_numeric($normalized) || (float) $normalized < 0) {
                                $fail('Enter a valid price (e.g. 2.70).');
                            }
                        };
                    }),
                'fill' => fn (Product $record): ?string => $record->cost !== null
                    ? number_format((float) $record->cost, 2, '.', '')
                    : null,
                'save' => function (Product $record, mixed $value): void {
                    if (is_string($value)) {
                        $value = str_replace([' ', ','], ['', '.'], trim($value));
                    }
                    $price = (float) $this->doubleClickValidate($value, ['required', 'numeric', 'min:0']);
                    $record->update(['cost' => round($price, 2)]);
                },
            ],
        ];
    }
}
