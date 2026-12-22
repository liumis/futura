<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Support\DoubleClickCellEdit;
use App\Filament\Admin\Support\QuantityTableSummaries;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Models\ProductType;
use App\Services\ActivityLogger;
use App\Services\ExternalStockImporter;
use App\Services\IncomingStock;
use App\Services\StockManualUpdateLogger;
use App\Support\Money;
use App\Support\UploadLimits;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use UnitEnum;

class Stock extends Page implements HasTable
{
    use HasDoubleClickCellEdit;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    protected static ?string $navigationLabel = 'Current stock';

    protected static ?string $title = 'Current stock';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.admin.pages.stock';

    /** @var array<string, int> product id => pending write-off amount */
    public array $writeOffAmounts = [];

    /** @var array<int, float> color_id => total stock meters (current table page) */
    protected array $colorStockMetersCache = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public function getSubheading(): ?string
    {
        return 'Double-click Write off to set amounts, then confirm with Write off (optional comment). Increases come from Import to stock / Excel. Document batches later under Manual write-off.';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Product::query()->with(['productType', 'color.collection']))
            ->columns($this->stockTableColumns())
            ->filters([
                Tables\Filters\SelectFilter::make('product_type_id')
                    ->label('Type')
                    ->relationship('productType', 'name')
                    ->searchable()
                    ->preload(),

                Tables\Filters\SelectFilter::make('collection')
                    ->label('Collection')
                    ->relationship('color.collection', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->recordActions([])
            ->recordClasses(fn (Product $record): ?string => $this->stockRowClasses($record))
            ->defaultSort('stock_code')
            ->paginated([20, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading('No stock items')
            ->emptyStateDescription('Products will appear here once they are added to the catalog.');
    }

    /**
     * @return list<\Filament\Tables\Columns\Column>
     */
    protected function stockTableColumns(): array
    {
        $incoming = IncomingStock::load();

        $columns = [
            Tables\Columns\TextColumn::make('stock_code')
                ->label('CODE')
                ->getStateUsing(fn (Product $record): string => $record->stockReportCode())
                ->searchable(query: function (Builder $query, string $search): Builder {
                    return $query->where(function (Builder $inner) use ($search): void {
                        $inner->where('alternative_code', 'like', '%'.$search.'%')
                            ->orWhere('product_code', 'like', '%'.$search.'%');
                    });
                })
                ->sortable(query: function (Builder $query, string $direction): Builder {
                    return $query
                        ->orderByRaw("COALESCE(NULLIF(alternative_code, ''), product_code) ".$direction)
                        ->orderBy('id');
                }),

            Tables\Columns\TextColumn::make('stock_description')
                ->label('DESCRIPTION')
                ->getStateUsing(fn (Product $record): string => $record->stockReportDescription())
                ->searchable(query: function (Builder $query, string $search): Builder {
                    return $query->where(function (Builder $inner) use ($search): void {
                        $inner->where('name', 'like', '%'.$search.'%')
                            ->orWhere('product_code', 'like', '%'.$search.'%')
                            ->orWhereHas('color', function (Builder $color) use ($search): void {
                                $color->where('color_name', 'like', '%'.$search.'%')
                                    ->orWhere('color_code', 'like', '%'.$search.'%');
                            })
                            ->orWhereHas('color.collection', function (Builder $collection) use ($search): void {
                                $collection->where('name', 'like', '%'.$search.'%');
                            });
                    });
                })
                ->wrap(),

            DoubleClickCellEdit::enable(
                Tables\Columns\TextColumn::make('color.collection.name')
                    ->label('Collection')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                'collection',
                fn (Product $record): bool => $record->color_id !== null,
            ),

            DoubleClickCellEdit::enable(
                Tables\Columns\TextColumn::make('color.color_name')
                    ->label('Color/Name')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                'color_name',
                fn (Product $record): bool => $record->color_id !== null,
            ),

            DoubleClickCellEdit::enable(
                Tables\Columns\TextColumn::make('color.color_code')
                    ->label('Color code')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                'color_code',
                fn (Product $record): bool => $record->color_id !== null,
            ),

            Tables\Columns\TextColumn::make('name')
                ->label('Size (m)')
                ->getStateUsing(fn (Product $record): ?string => $record->isCatalog() ? null : (string) $record->name)
                ->placeholder('—')
                ->searchable()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),

            DoubleClickCellEdit::enable(
                Tables\Columns\TextColumn::make('product_code')
                    ->label('Product code')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                'product_code',
            ),

            Tables\Columns\TextColumn::make('alternative_code')
                ->label('Alternative code')
                ->searchable()
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),

            Tables\Columns\TextColumn::make('cost')
                ->label('Cost')
                ->money(Money::currency())
                ->getStateUsing(fn (Product $record): float => $record->collectionUnitCost())
                ->placeholder('—')
                ->summarize(QuantityTableSummaries::euroTotal()),

            Tables\Columns\TextColumn::make('current_amount')
                ->label('Stock items')
                ->numeric()
                ->alignEnd()
                ->sortable()
                ->summarize(QuantityTableSummaries::integerTotal()),

            Tables\Columns\TextColumn::make('stock_meters')
                ->label('Stock (m)')
                ->getStateUsing(fn (Product $record): ?float => $record->sizeMeters() === null
                    ? null
                    : $record->stockMeters())
                ->formatStateUsing(function (mixed $state): string {
                    if ($state === null || $state === '') {
                        return '—';
                    }

                    return rtrim(rtrim(number_format((float) $state, 3, '.', ''), '0'), '.');
                })
                ->placeholder('—')
                ->alignEnd()
                ->sortable(query: function (Builder $query, string $direction): Builder {
                    return $query->orderByRaw(Product::stockMetersSqlExpression().' '.$direction);
                })
                ->summarize(QuantityTableSummaries::stockMetersSqlTotal()),
        ];

        foreach ($incoming->shipments() as $shipment) {
            $cargoId = $shipment['id'];
            $tooltip = 'Incoming factory order · '.$shipment['status'];
            if (filled($shipment['eta'])) {
                $tooltip .= ' · ETA '.$shipment['eta'];
            }

            $columns[] = Tables\Columns\TextColumn::make('incoming_'.$cargoId)
                ->label($shipment['label'])
                ->headerTooltip($tooltip)
                ->getStateUsing(fn (Product $record): ?float => $incoming->metersOrNull((int) $record->id, $cargoId))
                ->formatStateUsing(fn (mixed $state): string => QuantityTableSummaries::formatMeters((float) $state))
                ->placeholder('—')
                ->alignEnd()
                ->toggleable()
                ->summarize($this->incomingMetersSummary($incoming, $cargoId));
        }

        $columns[] = Tables\Columns\TextColumn::make('incoming_total')
            ->label('Total incoming')
            ->headerTooltip('Unreceived factory orders, meters')
            ->getStateUsing(fn (Product $record): ?float => $incoming->totalMetersOrNull((int) $record->id))
            ->formatStateUsing(fn (mixed $state): string => QuantityTableSummaries::formatMeters((float) $state))
            ->placeholder('—')
            ->alignEnd()
            ->summarize($this->incomingMetersSummary($incoming));

        $columns[] = DoubleClickCellEdit::enable(
            Tables\Columns\TextColumn::make('write_off')
                ->label('Write off')
                ->getStateUsing(function (Product $record): string {
                    $key = (string) $record->getKey();

                    return isset($this->writeOffAmounts[$key])
                        ? (string) $this->writeOffAmounts[$key]
                        : '';
                })
                ->placeholder('—')
                ->alignEnd()
                ->tooltip(fn (Product $record): string => (int) $record->current_amount < 1
                    ? 'No stock to write off'
                    : 'Double-click to set amount, then confirm with Write off (max '.(int) $record->current_amount.')'),
            'write_off',
            fn (Product $record): bool => (int) $record->current_amount >= 1,
        );

        return $columns;
    }

    protected function incomingMetersSummary(IncomingStock $incoming, ?int $cargoId = null): Summarizer
    {
        return Summarizer::make()
            ->label('Total')
            ->using(function (\Illuminate\Database\Query\Builder $query) use ($incoming, $cargoId): string {
                $productIds = $query->pluck('id');

                return QuantityTableSummaries::formatMeters(
                    $incoming->totalMetersForProducts($productIds, $cargoId),
                );
            });
    }

    protected function stockRowClasses(Product $record): ?string
    {
        if ((int) $record->current_amount === 0) {
            return 'ss-stock-row--zero';
        }

        if ($record->isCatalog() || $record->color_id === null) {
            return null;
        }

        $color = $record->color;
        $recommended = (int) ($color !== null ? $color->recommended_stock : 0);
        if ($recommended <= 0) {
            return null;
        }

        $colorId = (int) $record->color_id;
        if ($this->colorStockMeters($colorId) < $recommended) {
            return 'ss-stock-row--low';
        }

        return null;
    }

    protected function colorStockMeters(int $colorId): float
    {
        if ($colorId <= 0) {
            return 0.0;
        }

        if ($this->colorStockMetersCache === []) {
            $records = $this->cachedTableRecords ?? null;
            $items = null;
            if ($records instanceof AbstractPaginator) {
                $items = $records->getCollection();
            } elseif (is_iterable($records)) {
                $items = collect($records);
            }

            if ($items !== null) {
                $colorIds = $items
                    ->pluck('color_id')
                    ->filter(fn (mixed $id): bool => filled($id))
                    ->map(fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
                foreach (Color::stockMetersByIds($colorIds) as $id => $meters) {
                    $this->colorStockMetersCache[(int) $id] = (float) $meters;
                }
            }
        }

        if (! array_key_exists($colorId, $this->colorStockMetersCache)) {
            foreach (Color::stockMetersByIds([$colorId]) as $id => $meters) {
                $this->colorStockMetersCache[(int) $id] = (float) $meters;
            }
        }

        return (float) ($this->colorStockMetersCache[$colorId] ?? 0.0);
    }

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return Product::query()->with(['productType', 'color.collection'])->find($key);
    }

    /**
     * @return array<string, array{label: string, form: mixed, fill: \Closure, save: \Closure, can?: \Closure, description?: mixed}>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'collection' => [
                'label' => 'Collection',
                'description' => 'Updates the color’s collection for every product that shares this color.',
                'can' => fn (Product $record): bool => $record->color !== null,
                'form' => fn (): Select => Select::make('value')
                    ->label('Collection')
                    ->options(fn (): array => Collection::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required(),
                'fill' => function (Product $record): ?int {
                    $color = $record->color;

                    return $color instanceof Color ? $color->collection_id : null;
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
                'fill' => function (Product $record): ?string {
                    $color = $record->color;

                    return $color instanceof Color ? (string) $color->color_name : null;
                },
                'save' => function (Product $record, mixed $value): void {
                    $color = $record->color;
                    if (! $color instanceof Color) {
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
                'fill' => function (Product $record): ?string {
                    $color = $record->color;

                    return $color instanceof Color ? (string) $color->color_code : null;
                },
                'save' => function (Product $record, mixed $value): void {
                    $color = $record->color;
                    if (! $color instanceof Color) {
                        throw ValidationException::withMessages(['value' => 'This product has no color.']);
                    }

                    $code = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $color->update(['color_code' => $code]);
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
            'write_off' => [
                'label' => 'Write off',
                'description' => fn (Product $record): string => 'Pending amount for the Write off button (max '.(int) $record->current_amount.'). Leave empty to clear.',
                'can' => fn (Product $record): bool => (int) $record->current_amount >= 1,
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Write off amount')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->autofocus(),
                'fill' => function (Product $record): ?int {
                    $key = (string) $record->getKey();

                    return isset($this->writeOffAmounts[$key])
                        ? (int) $this->writeOffAmounts[$key]
                        : null;
                },
                'save' => function (Product $record, mixed $value): void {
                    $key = (string) $record->getKey();
                    $max = (int) $record->current_amount;

                    if ($value === null || $value === '') {
                        unset($this->writeOffAmounts[$key]);

                        return;
                    }

                    $amount = (int) $this->doubleClickValidate($value, [
                        'required',
                        'integer',
                        'min:1',
                        'max:'.$max,
                    ], ['value' => 'write off amount']);

                    $this->writeOffAmounts[$key] = $amount;
                },
            ],
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('confirmWriteOffs')
                ->label('Write off')
                ->icon('heroicon-o-minus-circle')
                ->color('danger')
                ->badge(fn (): ?string => ($count = $this->pendingWriteOffCount()) > 0 ? (string) $count : null)
                ->disabled(fn (): bool => $this->pendingWriteOffCount() === 0)
                ->modalHeading('Confirm write-off')
                ->modalDescription('Stock will be reduced for the lines below. History appears under Manual write-off.')
                ->modalSubmitActionLabel('Confirm write-off')
                ->form(function (): array {
                    $summary = collect($this->pendingWriteOffLines())
                        ->map(fn (array $line): string => sprintf(
                            '%s — write off %s (stock %s)',
                            e((string) $line['code']),
                            e(number_format($line['amount'])),
                            e(number_format($line['stock'])),
                        ))
                        ->implode('<br>');

                    return [
                        Placeholder::make('summary')
                            ->label('Items')
                            ->content(new HtmlString($summary !== '' ? $summary : '—')),
                        Textarea::make('comment')
                            ->label('Comment')
                            ->rows(3)
                            ->maxLength(2000)
                            ->placeholder('Optional reason for this write-off'),
                    ];
                })
                ->action(function (array $data): void {
                    $this->confirmPendingWriteOffs(
                        filled($data['comment'] ?? null) ? trim((string) $data['comment']) : null,
                    );
                }),
            Action::make('exportExcel')
                ->label('Export to Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn (): ?StreamedResponse => $this->exportStockExcel()),
            Action::make('importExcel')
                ->label('Update from Excel')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Update stock from Excel / PDF')
                ->modalDescription('Sets current stock from an external warehouse balances file (Prekė / Kiekis). Leather titles (Dirbtinė oda) create or update products; other rows are catalogs. Leather quantities in meters are converted to rolls using the size from the title. Product codes and costs are updated. Rows below “PAVYZDŽIŲ - Pavyzdžių sandėlis” update Reservations instead of warehouse stock.')
                ->modalSubmitActionLabel('Update stock')
                ->form([
                    UploadLimits::apply(
                        FileUpload::make('file')
                            ->label('Excel or PDF file')
                            ->acceptedFileTypes([
                                '.xls',
                                '.xlsx',
                                '.pdf',
                                'application/pdf',
                                'application/vnd.ms-excel',
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/octet-stream',
                                'application/CDFV2',
                                'application/x-cfb',
                                'application/vnd.ms-office',
                            ])
                            ->disk('local')
                            ->directory('stock-excel-imports')
                            ->visibility('private')
                            ->required(),
                        'Classic .xls / .xlsx or Likučiai PDF from the external system. Leather is matched or created from the title (collection, color, size). Other rows become catalogs.',
                    ),
                ])
                ->action(function (array $data): void {
                    $this->importStockFromExcel($data['file'] ?? null);
                }),
        ];
    }

    public function exportStockExcel(): ?StreamedResponse
    {
        $query = $this->getFilteredTableQuery() ?? Product::query();
        $products = (clone $query)
            ->with(['productType', 'color.collection'])
            ->reorder()
            ->orderBy('product_code')
            ->orderBy('id')
            ->get();

        if ($products->isEmpty()) {
            Notification::make()
                ->title('No stock items to export')
                ->warning()
                ->send();

            return null;
        }

        $fileName = 'current-stock-'.now()->format('Ymd-His').'.xls';

        ActivityLogger::logReportDownloaded('Current stock Excel export', 'xls', properties: [
            'file_name' => $fileName,
            'count' => $products->count(),
        ]);

        $incoming = IncomingStock::load();

        $headers = [
            'CODE',
            'DESCRIPTION',
            'Type',
            'Collection',
            'Color/Name',
            'Color code',
            'Size (m)',
            'Product code',
            'Alternative code',
            'Cost',
            'Stock items',
            'Stock (m)',
        ];

        foreach ($incoming->shipments() as $shipment) {
            $headers[] = $shipment['label'];
        }

        $headers[] = 'Total incoming';

        $rows = [];
        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $productType = $product->productType;
            $color = $product->color;
            $collection = $color instanceof Color ? $color->collection : null;
            $stockMeters = $product->sizeMeters() === null ? null : $product->stockMeters();

            $row = [
                $product->stockReportCode(),
                $product->stockReportDescription(),
                $productType instanceof ProductType ? (string) $productType->name : '',
                $collection instanceof Collection ? (string) $collection->name : '',
                $color instanceof Color ? (string) $color->color_name : '',
                $color instanceof Color ? (string) $color->color_code : '',
                $product->isCatalog() ? '' : (string) ($product->name ?? ''),
                (string) ($product->product_code ?? ''),
                (string) ($product->alternative_code ?? ''),
                number_format($product->collectionUnitCost(), 2, '.', ''),
                (string) (int) $product->current_amount,
                $stockMeters === null
                    ? ''
                    : rtrim(rtrim(number_format((float) $stockMeters, 3, '.', ''), '0'), '.'),
            ];

            foreach ($incoming->shipments() as $shipment) {
                $row[] = IncomingStock::formatMeters($incoming->metersOrNull((int) $product->id, $shipment['id']));
            }

            $row[] = IncomingStock::formatMeters($incoming->totalMetersOrNull((int) $product->id));
            $rows[] = $row;
        }

        return response()->streamDownload(function () use ($headers, $rows): void {
            echo "\xEF\xBB\xBF";
            echo '<table border="1"><thead><tr>';
            foreach ($headers as $header) {
                echo '<th>'.e($header).'</th>';
            }
            echo '</tr></thead><tbody>';

            foreach ($rows as $row) {
                echo '<tr>';
                foreach ($row as $cell) {
                    echo '<td>'.e((string) $cell).'</td>';
                }
                echo '</tr>';
            }

            echo '</tbody></table>';
        }, $fileName, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
        ]);
    }

    public function pendingWriteOffCount(): int
    {
        return count($this->pendingWriteOffLines());
    }

    /**
     * @return list<array{product: Product, amount: int, code: string, stock: int}>
     */
    public function pendingWriteOffLines(): array
    {
        $lines = [];

        foreach ($this->writeOffAmounts as $productId => $amount) {
            $amount = (int) $amount;

            if ($amount < 1) {
                continue;
            }

            $product = Product::query()->find($productId);

            if (! $product) {
                continue;
            }

            $lines[] = [
                'product' => $product,
                'amount' => $amount,
                'code' => (string) ($product->product_code ?: '#'.$product->getKey()),
                'stock' => (int) $product->current_amount,
            ];
        }

        return $lines;
    }

    public function confirmPendingWriteOffs(?string $comment = null): void
    {
        $lines = $this->pendingWriteOffLines();

        if ($lines === []) {
            Notification::make()
                ->title('Nothing to write off')
                ->body('Enter a write-off amount on at least one product first.')
                ->warning()
                ->send();

            return;
        }

        try {
            DB::transaction(function () use ($lines, $comment): void {
                foreach ($lines as $line) {
                    StockManualUpdateLogger::writeOff($line['product'], $line['amount'], $comment);
                }
            });
        } catch (ValidationException $exception) {
            Notification::make()
                ->title('Write-off failed')
                ->body(collect($exception->errors())->flatten()->first() ?: $exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $totalUnits = collect($lines)->sum('amount');
        $this->writeOffAmounts = [];
        $this->resetTable();

        Notification::make()
            ->title('Stock written off')
            ->body(sprintf(
                'Removed %s unit(s) across %s product(s). Logged under Manual write-off.',
                number_format($totalUnits),
                number_format(count($lines)),
            ))
            ->success()
            ->send();
    }

    public function importStockFromExcel(mixed $path): void
    {
        if (is_array($path)) {
            $path = $path[0] ?? null;
        }

        $relative = is_string($path) ? $path : '';

        if ($relative === '' || ! Storage::disk('local')->exists($relative)) {
            Notification::make()
                ->title('No Excel file selected')
                ->danger()
                ->send();

            return;
        }

        $absolute = Storage::disk('local')->path($relative);

        try {
            $result = app(ExternalStockImporter::class)->import($absolute, basename($relative));
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not update stock')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        } finally {
            Storage::disk('local')->delete($relative);
        }

        $body = sprintf(
            '%s created, %s stock updated, %s unchanged, %s code(s) not imported.',
            number_format($result['created'] ?? 0),
            number_format($result['updated']),
            number_format($result['unchanged']),
            number_format($result['unmatched']),
        );

        if ($result['unmatched_codes'] !== []) {
            $body .= ' Missing: '.implode(', ', array_slice($result['unmatched_codes'], 0, 8));
            if ($result['unmatched'] > 8) {
                $body .= '…';
            }
        }

        if (($result['reservations_updated'] ?? 0) > 0 || ($result['reservations_unchanged'] ?? 0) > 0) {
            $body .= sprintf(
                ' Reservations: %s updated, %s unchanged.',
                number_format($result['reservations_updated'] ?? 0),
                number_format($result['reservations_unchanged'] ?? 0),
            );
        }

        Notification::make()
            ->title('Stock updated from Excel')
            ->body($body)
            ->success()
            ->send();
    }

    /**
     * @return array{products: int, units: int}
     */
    public function stockSummary(): array
    {
        $query = $this->getFilteredTableQuery() ?? Product::query();
        $productIds = (clone $query)->pluck('id');

        return [
            'products' => (int) (clone $query)->count(),
            'units' => (int) (clone $query)->sum('current_amount'),
            'incoming_meters' => IncomingStock::load()->totalMetersForProducts($productIds),
        ];
    }
}
