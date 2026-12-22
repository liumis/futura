<?php

namespace App\Filament\Admin\Resources\Cargos\Concerns;

use App\Enums\CargoStatus;
use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Cargos\Pages\CreateCargo;
use App\Filament\Admin\Resources\Cargos\Pages\EditCargo;
use App\Models\CargoItem;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Services\CargoQuickOrderParser;
use App\Services\ColorReorderPolicy;
use App\Services\FactoryOrderWindow;
use App\Services\WarehouseOrderSuggester;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View as ViewContract;
use Livewire\Attributes\Renderless;

trait HandlesCargoQuickOrder
{
    /**
     * @var array{raw_text: string, lines: list<array<string, mixed>>, summary: string}
     */
    public array $quickOrderDraft = [
        'raw_text' => '',
        'lines' => [],
        'summary' => '',
    ];

    public bool $orderCartOpen = false;

    /**
     * Must-order lines that Auto checked order left unchecked, keyed by product id.
     *
     * @var array<string, int>
     */
    public array $autoOrderOptionalAmounts = [];

    /**
     * @var array<string, string>
     */
    public array $autoOrderOptionalNotes = [];

    public function quickOrderAction(): Action
    {
        return Action::make('quickOrder')
            ->label('Quick order')
            ->icon('heroicon-o-bolt')
            ->color('gray')
            ->modalHeading('Quick order')
            ->modalDescription('Paste plain text from an email. Map collection/color codes and amounts, edit, then add to this factory order.')
            ->modalWidth('5xl')
            ->schema([
                Grid::make(2)
                    ->schema([
                        Group::make([
                            Forms\Components\Textarea::make('raw_text')
                                ->label('Paste order text')
                                ->placeholder("agnona\n101 - 2 rit\nArctic - 50\n\nagnana 102 - 1\nAGNONA102ARCTIC30 — 3")
                                ->helperText('Orders are items/rolls (not meters). Missing qty = 1. Recognizes “full roll”, “single itm”, word numbers. Codes may have no spaces (AG135 / AGnona135). Prefer 30 m SKU when in stock, else 25 m. Collection typos are fuzzy-matched.')
                                ->rows(14)
                                ->required()
                                ->columnSpanFull(),

                            SchemaActions::make([
                                Action::make('processQuickOrderText')
                                    ->label('Process text')
                                    ->color('primary')
                                    ->action(function (Get $get, Set $set): void {
                                        $supplierId = $this->quickOrderSupplierId();
                                        $rawText = (string) ($get('raw_text') ?? '');
                                        $parser = app(CargoQuickOrderParser::class);
                                        $lines = $parser->parse($rawText, $supplierId);
                                        $summary = $parser->summary($lines);
                                        $set('lines', $lines);
                                        $set('summary', $summary);
                                        $this->rememberQuickOrderDraft($rawText, $lines, $summary);

                                        $matched = collect($lines)->where('matched', true)->count();
                                        $soft = count($parser->unconfirmedSoftMatches($lines));

                                        Notification::make()
                                            ->title($matched > 0
                                                ? "Recognized {$matched} item(s)"
                                                : 'No products matched')
                                            ->body($matched === 0
                                                ? 'Check the codes or select a supplier first.'
                                                : ($soft > 0
                                                    ? "{$soft} soft match(es) need confirmation (orange/red)."
                                                    : null))
                                            ->{$matched > 0 ? ($soft > 0 ? 'warning' : 'success') : 'warning'}()
                                            ->send();
                                    }),
                            ]),
                        ])->columnSpan(1),

                        Group::make([
                            Forms\Components\Repeater::make('lines')
                                ->label('Recognized items')
                                ->schema([
                                    Forms\Components\Hidden::make('product_id'),
                                    Forms\Components\Hidden::make('matched'),
                                    Forms\Components\Hidden::make('unit'),
                                    Forms\Components\Hidden::make('stock'),
                                    Forms\Components\Hidden::make('size_meters'),
                                    Forms\Components\Hidden::make('detail'),
                                    Forms\Components\Hidden::make('confidence'),
                                    Forms\Components\Hidden::make('needs_confirmation'),
                                    Forms\Components\Hidden::make('warning'),
                                    Forms\Components\TextInput::make('code')
                                        ->label('Code')
                                        ->disabled()
                                        ->dehydrated(),
                                    Forms\Components\TextInput::make('label')
                                        ->label('Product')
                                        ->disabled()
                                        ->dehydrated(),
                                    Forms\Components\TextInput::make('amount')
                                        ->label('Qty (rit)')
                                        ->numeric()
                                        ->minValue(0)
                                        ->required()
                                        ->live(debounce: 300)
                                        ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                            $amount = (int) $state;
                                            $size = $get('size_meters');
                                            $stock = $get('stock');
                                            $matched = (bool) $get('matched');
                                            $warning = (string) ($get('warning') ?? '');

                                            if (! $matched) {
                                                $set('detail', $warning !== '' ? $warning : 'Not matched');

                                                return;
                                            }

                                            if ($size) {
                                                $meters = $amount * (float) $size;
                                                $detail = sprintf(
                                                    '%d rit × %s m = %s m · stock %s',
                                                    $amount,
                                                    rtrim(rtrim(number_format((float) $size, 2, '.', ''), '0'), '.'),
                                                    rtrim(rtrim(number_format($meters, 2, '.', ''), '0'), '.'),
                                                    $stock === null ? '—' : $stock,
                                                );
                                            } else {
                                                $detail = sprintf(
                                                    '%d rit · stock %s',
                                                    $amount,
                                                    $stock === null ? '—' : $stock,
                                                );
                                            }

                                            if ($warning !== '') {
                                                $detail .= ' · '.$warning;
                                            }

                                            $set('detail', $detail);
                                        }),
                                    Forms\Components\Placeholder::make('detail_view')
                                        ->label('Details')
                                        ->content(fn (Get $get): string => (string) ($get('detail') ?? '')),
                                    Forms\Components\Placeholder::make('match_warning')
                                        ->label('Match')
                                        ->content(function (Get $get): string {
                                            $confidence = (string) ($get('confidence') ?? '');
                                            $warning = (string) ($get('warning') ?? '');
                                            if (! (bool) ($get('matched') ?? false)) {
                                                return '⛔ '.$warning;
                                            }

                                            return match ($confidence) {
                                                'low' => '🔴 '.$warning,
                                                'medium' => '🟠 '.$warning,
                                                default => $warning !== '' ? $warning : 'OK',
                                            };
                                        })
                                        ->visible(fn (Get $get): bool => (string) ($get('warning') ?? '') !== ''
                                            || in_array((string) ($get('confidence') ?? ''), ['low', 'medium', 'none'], true)),
                                    Forms\Components\Toggle::make('confirmed')
                                        ->label('Confirm soft match')
                                        ->helperText('Required before adding uncertain matches.')
                                        ->visible(fn (Get $get): bool => (bool) ($get('needs_confirmation') ?? false))
                                        ->live()
                                        ->dehydrated(),
                                ])
                                ->columns(3)
                                ->addable(false)
                                ->deletable()
                                ->reorderable(false)
                                ->default([])
                                ->live()
                                ->afterStateUpdated(function (?array $state, Get $get, Set $set): void {
                                    $summary = app(CargoQuickOrderParser::class)->summary($state ?? []);
                                    $set('summary', $summary);
                                    $this->rememberQuickOrderDraft(
                                        (string) ($get('raw_text') ?? ''),
                                        $state ?? [],
                                        $summary,
                                    );
                                })
                                ->itemLabel(function (array $state): ?string {
                                    $flag = match ((string) ($state['confidence'] ?? '')) {
                                        'low' => '🔴 ',
                                        'medium' => '🟠 ',
                                        'none' => '⛔ ',
                                        default => '',
                                    };

                                    return $flag.($state['code'] ?? null).' · '.($state['amount'] ?? 0);
                                })
                                ->columnSpanFull(),

                            Forms\Components\Textarea::make('summary')
                                ->label('Order summary')
                                ->rows(6)
                                ->disabled()
                                ->dehydrated(false)
                                ->columnSpanFull(),
                        ])->columnSpan(1),
                    ]),
            ])
            ->fillForm(fn (): array => [
                'raw_text' => (string) ($this->quickOrderDraft['raw_text'] ?? ''),
                'lines' => is_array($this->quickOrderDraft['lines'] ?? null)
                    ? $this->quickOrderDraft['lines']
                    : [],
                'summary' => (string) ($this->quickOrderDraft['summary'] ?? ''),
            ])
            ->modalSubmitActionLabel('Add to order')
            ->action(function (array $data): void {
                $lines = is_array($data['lines'] ?? null) ? $data['lines'] : [];
                $rawText = (string) ($data['raw_text'] ?? '');
                $parser = app(CargoQuickOrderParser::class);
                $summary = $parser->summary($lines);
                $this->rememberQuickOrderDraft($rawText, $lines, $summary);

                $pending = $parser->unconfirmedSoftMatches($lines);
                if ($pending !== []) {
                    Notification::make()
                        ->title('Confirm soft matches first')
                        ->body(count($pending).' line(s) need the Confirm toggle (orange/red).')
                        ->danger()
                        ->send();

                    return;
                }

                $this->applyQuickOrderLines($lines);
                $this->orderCartOpen = $this->orderCartCount() > 0;
            });
    }

    public function autoOrderAction(): Action
    {
        return Action::make('autoOrder')
            ->label('Auto order')
            ->icon('heroicon-o-sparkles')
            ->color('primary')
            ->tooltip('Prefill must-order lines (stock + on order below limit), qty toward order-up-to, with factory notes')
            ->action(function (): void {
                $this->applyAutoOrder();
            });
    }

    public function expandOrderCartAction(): Action
    {
        return Action::make('expandOrderCart')
            ->label('Expand cart')
            ->modalHeading('Order cart')
            ->modalDescription(fn (): string => $this->orderCartCount().' item(s) on this factory order')
            ->modalWidth('7xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            // Keep in header action cache for mountAction(), but don't show a header button.
            ->extraAttributes([
                'class' => 'hidden',
                'style' => 'display:none !important',
            ])
            ->modalContent(fn (): ViewContract => view(
                'filament.admin.components.cargo-order-cart-expanded',
                ['items' => $this->orderCartExpandedItems],
            ))
            ->extraModalFooterActions(fn (): array => [
                $this->addOrderCartLineAction(),
                $this->saveOrderFromCartAction(),
            ]);
    }

    /**
     * Create (new order) or Save (edit) from the expanded cart modal.
     */
    public function saveOrderFromCartAction(): Action
    {
        $isCreate = $this instanceof CreateCargo;

        return Action::make('saveOrderFromCart')
            ->label($isCreate ? 'Create' : 'Save')
            ->icon('heroicon-o-check')
            ->color('primary')
            ->disabled(fn (): bool => $this->orderCartCount() < 1)
            ->cancelParentActions()
            ->action(function (): void {
                $this->submitWarehouseOrderFromCart();
            });
    }

    /**
     * Same path as the page Create / Save button (incl. ordered-status email confirm).
     */
    protected function submitWarehouseOrderFromCart(): void
    {
        $this->form->validate();

        if (method_exists($this, 'isOrderedStatus') && $this->isOrderedStatus()) {
            $this->replaceMountedAction('confirmWarehouseOrder');

            return;
        }

        if (method_exists($this, 'isTransitioningToOrdered') && $this->isTransitioningToOrdered()) {
            $this->replaceMountedAction('confirmWarehouseOrder');

            return;
        }

        if ($this instanceof CreateCargo) {
            $this->sendEmailAfterCreate = false;
            $this->pendingEmailBody = null;
            $this->create();

            return;
        }

        if ($this instanceof EditCargo) {
            $this->sendEmailAfterSave = false;
            $this->pendingEmailBody = null;
            $this->save();
        }
    }

    public function addOrderCartLineAction(): Action
    {
        return Action::make('addOrderCartLine')
            ->label('Add line')
            ->icon('heroicon-o-plus')
            ->color('gray')
            ->modalHeading('Add line to order cart')
            ->modalSubmitActionLabel('Add')
            ->modalWidth('lg')
            ->schema([
                Forms\Components\Select::make('product_id')
                    ->label('Product')
                    ->placeholder('Search code, color, collection…')
                    ->searchable()
                    ->required()
                    ->native(false)
                    ->getSearchResultsUsing(fn (string $search): array => $this->searchOrderCartProducts($search))
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (! is_numeric($value)) {
                            return null;
                        }

                        $product = Product::query()
                            ->with(['color.collection'])
                            ->find((int) $value);

                        return $product ? $this->orderCartProductOptionLabel($product) : null;
                    }),
                Forms\Components\TextInput::make('amount')
                    ->label('Qty (rolls)')
                    ->numeric()
                    ->required()
                    ->minValue(1)
                    ->default(1)
                    ->helperText('Rolls on this factory order.'),
                Forms\Components\TextInput::make('note')
                    ->label('Notes')
                    ->default(WarehouseOrderSuggester::DEFAULT_NOTE)
                    ->maxLength(500),
            ])
            ->action(function (array $data): void {
                $productId = (int) ($data['product_id'] ?? 0);
                $amount = max(1, (int) ($data['amount'] ?? 1));
                $note = trim((string) ($data['note'] ?? ''));

                if ($productId <= 0) {
                    Notification::make()
                        ->title('Select a product')
                        ->warning()
                        ->send();

                    return;
                }

                $this->addExpandedCartProduct($productId, $amount, $note !== '' ? $note : null);
            });
    }

    /**
     * @return array<int|string, string>
     */
    protected function searchOrderCartProducts(string $search): array
    {
        $supplierId = $this->quickOrderSupplierId();
        $term = trim($search);

        if ($supplierId === null) {
            return [];
        }

        $query = Product::query()
            ->with(['color.collection'])
            ->whereHas(
                'color.collection',
                fn ($builder) => $builder->where('supplier_id', $supplierId),
            )
            ->orderBy('product_code')
            ->limit(40);

        if ($term !== '') {
            $like = '%'.$term.'%';
            $query->where(function ($builder) use ($like): void {
                $builder
                    ->where('product_code', 'like', $like)
                    ->orWhere('alternative_code', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhereHas('color', function ($colorQuery) use ($like): void {
                        $colorQuery
                            ->where('color_code', 'like', $like)
                            ->orWhere('color_name', 'like', $like)
                            ->orWhereHas('collection', fn ($collectionQuery) => $collectionQuery->where('name', 'like', $like));
                    });
            });
        }

        return $query
            ->get()
            ->filter(fn (Product $product): bool => ! $product->isCatalog())
            ->mapWithKeys(fn (Product $product): array => [
                $product->getKey() => $this->orderCartProductOptionLabel($product),
            ])
            ->all();
    }

    protected function orderCartProductOptionLabel(Product $product): string
    {
        $code = trim((string) ($product->alternative_code ?: $product->product_code ?: $product->getKey()));
        $colorModel = $product->color instanceof Color ? $product->color : null;
        $collectionModel = $colorModel?->collection instanceof Collection
            ? $colorModel->collection
            : null;
        $collection = $collectionModel !== null ? trim((string) $collectionModel->name) : '';
        $colorCode = $colorModel !== null ? trim((string) $colorModel->color_code) : '';
        $colorName = $colorModel !== null ? trim((string) $colorModel->color_name) : '';
        $color = $colorCode !== '' && $colorName !== ''
            ? $colorCode.'-'.$colorName
            : ($colorName !== '' ? $colorName : $colorCode);
        $description = trim(implode(' ', array_filter([$collection, $color])));

        return $description !== '' ? $code.' — '.$description : $code;
    }

    public function addExpandedCartProduct(int $productId, int $amount, ?string $note = null): void
    {
        $amount = max(1, $amount);
        $product = Product::query()->with(['color.collection'])->find($productId);

        if ($product === null || $product->isCatalog()) {
            Notification::make()
                ->title('Product not found')
                ->danger()
                ->send();

            return;
        }

        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];
        $notes = is_array($this->data['cargo_notes'] ?? null)
            ? $this->data['cargo_notes']
            : [];

        $key = (string) $productId;
        $amounts[$key] = $amount;
        if ($note !== null) {
            $notes[$key] = $note;
        } elseif (! array_key_exists($key, $notes)) {
            $notes[$key] = WarehouseOrderSuggester::DEFAULT_NOTE;
        }

        $this->data['cargo_amounts'] = $amounts;
        $this->data['cargo_notes'] = $notes;
        $this->orderCartOpen = true;

        $this->dispatch('cargo-amounts-batch-synced', items: [[
            'productId' => $productId,
            'amount' => $amount,
            'note' => $notes[$key] ?? '',
        ]]);
        $this->dispatch('cargo-cost-recalculate');

        Notification::make()
            ->title('Line added')
            ->body($this->orderCartProductOptionLabel($product).' · '.$amount.' roll(s)')
            ->success()
            ->send();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    protected function rememberQuickOrderDraft(string $rawText, array $lines, string $summary): void
    {
        $this->quickOrderDraft = [
            'raw_text' => $rawText,
            'lines' => array_values($lines),
            'summary' => $summary,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    protected function applyQuickOrderLines(array $lines): void
    {
        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];

        $added = 0;
        $skipped = 0;
        $updated = [];

        foreach ($lines as $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $amount = (int) ($line['amount'] ?? 0);

            if ($productId <= 0 || $amount <= 0 || ! ($line['matched'] ?? false)) {
                $skipped++;

                continue;
            }

            $key = (string) $productId;
            // Replace so re-applying an edited quick order updates qty instead of stacking.
            $amounts[$key] = $amount;
            $updated[] = [
                'productId' => $productId,
                'amount' => $amount,
            ];
            $added++;
        }

        $this->data['cargo_amounts'] = $amounts;

        Notification::make()
            ->title($added > 0 ? 'Quick order applied' : 'Nothing applied')
            ->body(sprintf('Updated %d line(s)%s.', $added, $skipped > 0 ? ", skipped {$skipped}" : ''))
            ->{$added > 0 ? 'success' : 'warning'}()
            ->send();

        if ($updated !== []) {
            $this->dispatch('cargo-amounts-batch-synced', items: $updated);
        }

        $this->dispatch('cargo-cost-recalculate');
    }

    protected function quickOrderSupplierId(): ?int
    {
        $supplierId = $this->data['supplier_id'] ?? null;

        if (blank($supplierId)) {
            $supplierId = $this->form->getRawState()['supplier_id'] ?? null;
        }

        return filled($supplierId) ? (int) $supplierId : null;
    }

    public function toggleOrderCart(): void
    {
        $this->orderCartOpen = ! $this->orderCartOpen;
    }

    #[Renderless]
    public function onCargoAmountInputUpdated(int $productId, int $amount): void
    {
        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];
        $amounts[(string) $productId] = max(0, $amount);
        $this->data['cargo_amounts'] = $amounts;

        if ($this->orderCartCount() > 0) {
            $this->orderCartOpen = true;
        } elseif ($amount <= 0) {
            // keep panel state; badge will show 0 items
        }

        $this->dispatch('cargo-amount-synced', productId: $productId, amount: max(0, $amount));
        $this->dispatch('cargo-cost-recalculate');
    }

    #[Renderless]
    public function onCargoNoteInputUpdated(int $productId, string $note): void
    {
        $notes = is_array($this->data['cargo_notes'] ?? null)
            ? $this->data['cargo_notes']
            : [];
        $notes[(string) $productId] = $note;
        $this->data['cargo_notes'] = $notes;
    }

    #[Renderless]
    public function onCargoCostInputUpdated(int $productId, mixed $cost): void
    {
        $costs = is_array($this->data['cargo_costs'] ?? null)
            ? $this->data['cargo_costs']
            : [];
        $costs[(string) $productId] = is_numeric($cost) ? (float) $cost : null;
        $this->data['cargo_costs'] = $costs;
        $this->dispatch('cargo-cost-recalculate');
    }

    public function updateColorRecommendedStock(int $colorId, mixed $value = null): void
    {
        if ($colorId <= 0) {
            return;
        }

        $recommended = max(0, (int) $value);

        Color::query()->whereKey($colorId)->update([
            'recommended_stock' => $recommended,
        ]);

        $this->dispatch('cargo-recommended-stock-updated', colorId: $colorId, amount: $recommended);
    }

    /**
     * Prefill must-order lines (Darbai: stock + plaukia < limit), qty toward orderUpTo, default note.
     *
     * Renderless: updating hundreds of amount fields must not re-render the full
     * warehouse-order form (multi-MB HTML). Inputs are synced via a single JS event.
     */
    #[Renderless]
    public function applyAutoOrder(): void
    {
        $supplierId = $this->quickOrderSupplierId();

        if ($supplierId === null) {
            Notification::make()
                ->title('Select a supplier first')
                ->warning()
                ->send();

            return;
        }

        $excludeCargoId = $this->currentCargoId();

        $suggestion = CargoResource::lowStockDefaultOrderAmounts($supplierId, $excludeCargoId);
        $notesPrefill = CargoResource::lowStockDefaultOrderNotes($supplierId, $excludeCargoId);
        $this->rememberAutoOrderOptionalLines($supplierId, $excludeCargoId);

        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];
        $notes = is_array($this->data['cargo_notes'] ?? null)
            ? $this->data['cargo_notes']
            : [];

        $updated = [];

        foreach ($suggestion as $productId => $defaultOrder) {
            $key = (string) $productId;
            $amounts[$key] = $defaultOrder;
            if (($notes[$key] ?? '') === '' && isset($notesPrefill[$key])) {
                $notes[$key] = $notesPrefill[$key];
            }
            $updated[] = [
                'productId' => (int) $productId,
                'amount' => $defaultOrder,
                'note' => $notes[$key] ?? '',
            ];
        }

        foreach ($this->autoOrderOptionalNotes as $productId => $note) {
            if (($notes[$productId] ?? '') === '') {
                $notes[$productId] = $note;
            }
        }

        $this->data['cargo_amounts'] = $amounts;
        $this->data['cargo_notes'] = $notes;

        $count = count($updated);
        $optionalCount = count($this->autoOrderOptionalAmounts);

        Notification::make()
            ->title($count > 0 || $optionalCount > 0 ? 'Auto order applied' : 'Nothing to auto-order')
            ->body($this->autoOrderAppliedBody($count, $optionalCount))
            ->{$count > 0 || $optionalCount > 0 ? 'success' : 'warning'}()
            ->send();

        if ($count > 0 || $optionalCount > 0) {
            $this->orderCartOpen = true;
        }

        $this->dispatch('cargo-amounts-batch-synced', items: $updated);
        $this->dispatch('cargo-cost-recalculate');
    }

    #[Renderless]
    public function updateOrderCartAmount(int $productId, mixed $amount = null): void
    {
        $qty = max(0, (int) $amount);
        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];
        $amounts[(string) $productId] = $qty;
        $this->data['cargo_amounts'] = $amounts;

        if ($qty === 0 && $this->orderCartCount() === 0 && $this->autoOrderOptionalAmounts === []) {
            $this->orderCartOpen = false;
        }

        $this->dispatch('cargo-amount-synced', productId: $productId, amount: $qty);
        $this->dispatch('cargo-cost-recalculate');
    }

    public function removeOrderCartItem(int $productId): void
    {
        $this->updateOrderCartAmount($productId, 0);
    }

    /**
     * Used from the expanded cart modal so the table re-renders after edits.
     */
    public function updateExpandedCartMeters(int $productId, mixed $meters = null): void
    {
        $product = Product::query()->find($productId);
        $size = $product?->sizeMeters();
        $meterQty = max(0, (float) $meters);
        $rolls = $size !== null && $size > 0
            ? (int) round($meterQty / $size)
            : (int) round($meterQty);

        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];
        $current = (int) ($amounts[(string) $productId] ?? $amounts[$productId] ?? 0);

        if ($current <= 0 && array_key_exists((string) $productId, $this->autoOrderOptionalAmounts)) {
            $this->autoOrderOptionalAmounts[(string) $productId] = max(0, $rolls);

            return;
        }

        $this->updateExpandedCartAmount($productId, $rolls);
    }

    public function toggleExpandedCartItem(int $productId): void
    {
        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];
        $current = (int) ($amounts[(string) $productId] ?? $amounts[$productId] ?? 0);

        if ($current > 0) {
            $this->updateExpandedCartAmount($productId, 0);

            return;
        }

        $restore = (int) ($this->autoOrderOptionalAmounts[(string) $productId] ?? 0);
        $this->updateExpandedCartAmount($productId, $restore > 0 ? $restore : 1);
    }

    public function updateExpandedCartAmount(int $productId, mixed $amount = null): void
    {
        $this->updateOrderCartAmount($productId, $amount);

        if ($this->orderCartCount() === 0 && $this->autoOrderOptionalAmounts === []) {
            $this->unmountAction();
        }
    }

    public function removeExpandedCartItem(int $productId): void
    {
        $this->updateExpandedCartAmount($productId, 0);
    }

    public function updateExpandedCartNote(int $productId, mixed $note = null): void
    {
        $notes = is_array($this->data['cargo_notes'] ?? null)
            ? $this->data['cargo_notes']
            : [];
        $notes[(string) $productId] = trim((string) $note);
        $this->data['cargo_notes'] = $notes;
    }

    #[Renderless]
    public function clearOrderCart(): void
    {
        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];
        $cleared = [];

        foreach ($amounts as $productId => $amount) {
            if ((int) $amount > 0) {
                $amounts[$productId] = 0;
                $cleared[] = [
                    'productId' => (int) $productId,
                    'amount' => 0,
                ];
            }
        }

        $this->data['cargo_amounts'] = $amounts;
        $this->autoOrderOptionalAmounts = [];
        $this->autoOrderOptionalNotes = [];
        $this->orderCartOpen = false;

        if ($cleared !== []) {
            $this->dispatch('cargo-amounts-batch-synced', items: $cleared);
        }

        $this->dispatch('cargo-cost-recalculate');
    }

    public function orderCartCount(): int
    {
        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];

        return collect($amounts)
            ->filter(fn ($amount): bool => (int) $amount > 0)
            ->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getOrderCartItemsProperty(): array
    {
        return $this->buildOrderCartItems();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getOrderCartExpandedItemsProperty(): array
    {
        return $this->buildOrderCartItems(includeOptional: true);
    }

    public function rememberAutoOrderOptionalLines(int $supplierId, ?int $excludeCargoId = null): void
    {
        $this->autoOrderOptionalAmounts = [];
        $this->autoOrderOptionalNotes = [];

        if ($supplierId <= 0) {
            return;
        }

        $result = WarehouseOrderSuggester::mustOrderForSupplier($supplierId, $excludeCargoId);

        foreach ($result['suggestions'] as $row) {
            if ((bool) ($row['auto_checked'] ?? true)) {
                continue;
            }

            $productId = (string) ((int) ($row['product_id'] ?? 0));
            if ($productId === '0') {
                continue;
            }

            $this->autoOrderOptionalAmounts[$productId] = max(0, (int) ($row['amount_rolls'] ?? 0));
            $this->autoOrderOptionalNotes[$productId] = (string) ($row['note'] ?? WarehouseOrderSuggester::DEFAULT_NOTE);
        }
    }

    public function autoOrderAppliedBody(int $checkedCount, int $optionalCount): string
    {
        if ($checkedCount > 0 && $optionalCount > 0) {
            return "Prefill {$checkedCount} must-order item(s). {$optionalCount} line(s) stay unchecked until you include them.";
        }

        if ($checkedCount > 0) {
            return "Prefill {$checkedCount} must-order item(s) (stock + on order below limit).";
        }

        if ($optionalCount > 0) {
            return "{$optionalCount} must-order line(s) are unchecked because Auto checked order is off. Check the ones to include.";
        }

        return 'No must-order products for this supplier (stock + on order covers the limit).';
    }

    /**
     * @return list<array{
     *     product_id: int,
     *     code: string,
     *     label: string,
     *     description: string,
     *     amount: int,
     *     note: string,
     *     size_meters: float|null,
     *     stock: int,
     *     stock_meters: float,
     *     color_stock_meters: float,
     *     recommended_meters: int,
     *     months: float|null,
     *     months_label: string|null,
     *     tooltip: string,
     *     is_low_stock: bool,
     *     on_order_rolls: int,
     *     on_order_meters: float,
     *     included: bool
     * }>
     */
    protected function buildOrderCartItems(bool $includeOptional = false): array
    {
        $amounts = is_array($this->data['cargo_amounts'] ?? null)
            ? $this->data['cargo_amounts']
            : [];
        $notes = is_array($this->data['cargo_notes'] ?? null)
            ? $this->data['cargo_notes']
            : [];

        $ids = collect($amounts)
            ->filter(fn ($amount): bool => (int) $amount > 0)
            ->keys()
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->values()
            ->all();

        if ($includeOptional) {
            foreach ($this->autoOrderOptionalAmounts as $productId => $suggested) {
                $id = (int) $productId;
                if ($id > 0 && (int) $suggested > 0 && ! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        $products = Product::query()
            ->with(['color.collection', 'color.products.productType'])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $onOrderRolls = $this->upcomingOnOrderRollsByProductIds($ids);
        $colorIds = $products
            ->map(fn (Product $product): int => (int) ($product->color_id ?? 0))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $excludeCargoId = $this->currentCargoId();
        $onOrderByColor = WarehouseOrderSuggester::onOrderMetersByColorIds($colorIds, $excludeCargoId);
        $avgs = ColorReorderPolicy::monthlyAvgByColor(ColorReorderPolicy::TRAILING_MONTHS);
        $classes = ColorReorderPolicy::classifyAbc($avgs);

        $items = [];

        foreach ($ids as $productId) {
            $product = $products->get($productId);
            if ($product === null) {
                continue;
            }

            $colorModel = $product->color instanceof Color ? $product->color : null;
            $collectionModel = $colorModel?->collection instanceof Collection
                ? $colorModel->collection
                : null;
            $collection = $collectionModel !== null ? (string) $collectionModel->name : null;
            $colorCode = $colorModel !== null ? trim((string) $colorModel->color_code) : '';
            $colorName = $colorModel !== null ? trim((string) $colorModel->color_name) : '';
            $color = trim(implode(' ', array_filter([$colorCode, $colorName])));
            $size = $product->sizeMeters();
            $stockMeters = $product->stockMeters();
            $colorId = (int) ($product->color_id ?? 0);
            $colorStockMeters = $colorId > 0 && $colorModel instanceof Color
                ? round((float) $colorModel->products
                    ->filter(fn ($row): bool => $row instanceof Product && ! $row->isCatalog())
                    ->sum(fn (Product $row): float => $row->stockMeters()), 3)
                : $stockMeters;
            $recommended = (int) ($colorModel?->recommended_stock ?? 0);
            $rollsOnOrder = (int) ($onOrderRolls[$productId] ?? 0);
            $onOrderMeters = $colorId > 0
                ? (float) ($onOrderByColor[$colorId] ?? 0.0)
                : ($size !== null && $size > 0 ? $rollsOnOrder * $size : (float) $rollsOnOrder);
            $position = $colorStockMeters + $onOrderMeters;
            $forecast = FactoryOrderWindow::lineForecast(
                $colorModel,
                $product,
                $colorStockMeters,
                $onOrderMeters,
                $recommended,
                $avgs,
                $classes,
            );

            $cartAmount = (int) ($amounts[(string) $productId] ?? $amounts[$productId] ?? 0);
            $included = $cartAmount > 0;
            $displayAmount = $included
                ? $cartAmount
                : (int) ($this->autoOrderOptionalAmounts[(string) $productId] ?? 0);
            $note = (string) ($notes[(string) $productId] ?? $notes[$productId] ?? '');
            if ($note === '' && ! $included) {
                $note = (string) ($this->autoOrderOptionalNotes[(string) $productId] ?? '');
            }

            $items[] = [
                'product_id' => $productId,
                'code' => $product->oldSystemOrderCode(),
                'label' => trim(implode(' · ', array_filter([
                    $collection,
                    $color !== '' ? $color : null,
                    $size ? $size.' m' : null,
                ]))),
                'description' => $product->oldSystemDescription(),
                'amount' => $displayAmount,
                'note' => $note,
                'included' => $included,
                'size_meters' => $size,
                'stock' => (int) $product->current_amount,
                'stock_meters' => $stockMeters,
                'color_stock_meters' => $colorStockMeters,
                'recommended_meters' => $recommended,
                'months' => $forecast['months'],
                'months_label' => $forecast['months_label'],
                'tooltip' => $forecast['tooltip'],
                'is_low_stock' => $recommended > 0 && $position < $recommended,
                'on_order_rolls' => $rollsOnOrder,
                'on_order_meters' => $onOrderMeters,
            ];
        }

        usort(
            $items,
            fn (array $left, array $right): int => strcasecmp($left['label'], $right['label']),
        );

        return $items;
    }

    /**
     * Rolls already on other factory orders that are not received yet.
     *
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    protected function upcomingOnOrderRollsByProductIds(array $productIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if ($ids === []) {
            return [];
        }

        $query = CargoItem::query()
            ->selectRaw('cargo_items.product_id as product_id, SUM(cargo_items.amount) as amount')
            ->join('cargos', 'cargos.id', '=', 'cargo_items.cargo_id')
            ->whereIn('cargo_items.product_id', $ids)
            ->where('cargos.status', '!=', CargoStatus::Received->value)
            ->groupBy('cargo_items.product_id');

        $currentCargoId = $this->currentCargoId();

        if ($currentCargoId) {
            $query->where('cargos.id', '!=', $currentCargoId);
        }

        return $query
            ->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->product_id => (int) $row->amount])
            ->all();
    }

    protected function currentCargoId(): ?int
    {
        $record = $this->record ?? null;
        if ($record === null) {
            return null;
        }

        $key = $record->getKey();

        return filled($key) ? (int) $key : null;
    }

    protected function cargoPageContent(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFormContentComponent(),
                View::make('filament.admin.components.cargo-order-cart'),
            ]);
    }
}
