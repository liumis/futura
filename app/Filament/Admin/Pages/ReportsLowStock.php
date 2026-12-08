<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Support\DoubleClickCellEdit;
use App\Filament\Admin\Support\QuantityTableSummaries;
use App\Models\Collection;
use App\Models\Color;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ReportsLowStock extends Page implements HasTable
{
    use HasDoubleClickCellEdit;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationLabel = 'Low stock';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    protected static ?int $navigationSort = 16;

    protected static ?string $title = 'Low stock';

    protected string $view = 'filament.admin.pages.reports-low-stock';

    public function table(Table $table): Table
    {
        $metersSql = Color::stockMetersSqlExpression();

        return $table
            ->query(fn (): Builder => $this->colorsQuery())
            ->columns([
                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('collection.name')
                        ->label('Collection')
                        ->searchable()
                        ->sortable(),
                    'collection',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('color_name')
                        ->label('Color')
                        ->searchable()
                        ->sortable(),
                    'color_name',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('color_code')
                        ->label('Color code')
                        ->searchable()
                        ->sortable(),
                    'color_code',
                ),

                Tables\Columns\TextColumn::make('stock_meters')
                    ->label('Total stock (m)')
                    ->getStateUsing(fn (Color $record): float => (float) ($record->stock_meters_total ?? $record->stockMeters()))
                    ->formatStateUsing(fn (float $state): string => self::formatMeters($state))
                    ->alignEnd()
                    ->sortable(query: function (Builder $query, string $direction) use ($metersSql): Builder {
                        return $query->orderByRaw($metersSql.' '.$direction);
                    })
                    ->color('danger')
                    ->weight('semibold')
                    ->summarize(Tables\Columns\Summarizers\Summarizer::make()
                        ->label('Total')
                        ->using(function (mixed $livewire) use ($metersSql): string {
                            if (! is_object($livewire) || ! method_exists($livewire, 'getFilteredSortedTableQuery')) {
                                return QuantityTableSummaries::formatMeters(0);
                            }

                            /** @var Builder|null $query */
                            $query = $livewire->getFilteredSortedTableQuery();
                            if ($query === null) {
                                return QuantityTableSummaries::formatMeters(0);
                            }

                            $total = (float) (clone $query)->toBase()
                                ->selectRaw("COALESCE(SUM({$metersSql}), 0) as aggregate")
                                ->value('aggregate');

                            return QuantityTableSummaries::formatMeters($total);
                        })),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('recommended_stock')
                        ->label('Recommended (m)')
                        ->numeric()
                        ->alignEnd()
                        ->sortable()
                        ->summarize(QuantityTableSummaries::integerTotal()),
                    'recommended_stock',
                ),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('collection_id')
                    ->label('Collection')
                    ->relationship('collection', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->paginated([25, 50, 100])
            ->emptyStateHeading('No low stock colors')
            ->emptyStateDescription('All colors are at or above their recommended stock.');
    }

    private function colorsQuery(): Builder
    {
        $metersSql = Color::stockMetersSqlExpression();

        return Color::query()
            ->with('collection')
            ->belowRecommendedStock()
            ->select('colors.*')
            ->selectRaw("{$metersSql} as stock_meters_total")
            ->orderByRaw("{$metersSql} asc");
    }

    /**
     * @return array{colors: int, total_meters: float, total_recommended: float, total_deficit: float}
     */
    public function summary(): array
    {
        $colors = $this->getFilteredTableQuery()?->get() ?? collect();

        $totalMeters = (float) $colors->sum(fn (Color $color): float => (float) ($color->stock_meters_total ?? $color->stockMeters()));
        $totalRecommended = (float) $colors->sum(fn (Color $color): float => (float) max(0, (int) $color->recommended_stock));

        return [
            'colors' => $colors->count(),
            'total_meters' => $totalMeters,
            'total_recommended' => $totalRecommended,
            'total_deficit' => max(0, $totalRecommended - $totalMeters),
        ];
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function formatMeters(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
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
                'description' => 'Updates this color’s collection everywhere it appears.',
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
                    ->label('Color')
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
        ];
    }
}
