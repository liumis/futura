<?php

namespace App\Filament\Admin\Resources\Orders\Concerns;

use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Order;
use App\Models\Package;
use App\Models\Product;
use App\Models\User;
use App\Services\CargoQuickOrderParser;
use App\Services\OrderCreateDraft;
use App\Services\OrderPackageCalculator;
use App\Services\ReservationService;
use App\Services\UpcomingStock;
use App\Support\CustomerVisibleStock;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Renderless;

trait HandlesOrderQuickOrder
{
    /**
     * @var array{raw_text: string, lines: list<array<string, mixed>>, summary: string, warehouse_comment: string, user_id: int|null}
     */
    public array $quickOrderDraft = [
        'raw_text' => '',
        'lines' => [],
        'summary' => '',
        'warehouse_comment' => '',
        'user_id' => null,
    ];

    public bool $orderCartOpen = false;

    public bool $orderCreateDraftRestored = false;

    protected ?float $orderCreateDraftPersistedAt = null;

    public function quickOrderAction(): Action
    {
        return Action::make('quickOrder')
            ->label('Quick order')
            ->icon('heroicon-o-bolt')
            ->color('gray')
            ->visible(fn (): bool => ! CustomerVisibleStock::isCustomerViewer())
            ->modalHeading('Quick order')
            ->modalWidth('5xl')
            ->schema([
                Forms\Components\Select::make('user_id')
                    ->label('Customer')
                    ->searchable()
                    ->preload()
                    ->helperText('Optional while drafting — required when you add lines to the order.')
                    ->options(fn (): array => $this->quickOrderCustomerOptions())
                    ->getSearchResultsUsing(fn (string $search): array => $this->quickOrderCustomerOptions($search))
                    ->getOptionLabelUsing(function (mixed $value): ?string {
                        if (blank($value)) {
                            return null;
                        }

                        $customer = User::query()->find((int) $value);

                        return $customer instanceof User
                            ? OrderResource::formatCustomerOptionLabel($customer)
                            : null;
                    })
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Get $get): void {
                        $this->rememberQuickOrderDraft(
                            (string) ($get('raw_text') ?? ''),
                            is_array($get('lines') ?? null) ? $get('lines') : [],
                            (string) ($get('summary') ?? ''),
                            trim((string) ($get('warehouse_comment') ?? '')),
                            filled($state) ? (int) $state : null,
                        );
                    })
                    ->visible(fn (): bool => ! CustomerVisibleStock::isCustomerViewer())
                    ->dehydrated(fn (): bool => ! CustomerVisibleStock::isCustomerViewer())
                    ->columnSpanFull(),

                Grid::make(2)
                    ->schema([
                        Group::make([
                            Forms\Components\Textarea::make('raw_text')
                                ->label('Paste order text')
                                ->rows(14)
                                ->required()
                                ->columnSpanFull(),

                            SchemaActions::make([
                                Action::make('processQuickOrderText')
                                    ->label('Process text')
                                    ->color('primary')
                                    ->action(function (Get $get, Set $set): void {
                                        $rawText = (string) ($get('raw_text') ?? '');
                                        $parser = app(CargoQuickOrderParser::class);
                                        $lines = $parser->parse($rawText, null);
                                        if (CustomerVisibleStock::isCustomerViewer()) {
                                            $lines = CustomerVisibleStock::maskQuickOrderLines($lines);
                                        }
                                        $summary = $parser->summary($lines);
                                        $set('lines', $lines);
                                        $set('summary', $summary);
                                        $this->rememberQuickOrderDraft(
                                            $rawText,
                                            $lines,
                                            $summary,
                                            trim((string) ($get('warehouse_comment') ?? '')),
                                            filled($get('user_id') ?? null) ? (int) $get('user_id') : null,
                                        );

                                        $matched = collect($lines)->where('matched', true)->count();
                                        $soft = count($parser->unconfirmedSoftMatches($lines));

                                        Notification::make()
                                            ->title($matched > 0
                                                ? "Recognized {$matched} item(s)"
                                                : 'No products matched')
                                            ->body($matched === 0
                                                ? 'Check the codes against product / alternative codes.'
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
                                ->extraAttributes(['class' => 'fi-quick-order-recognized'])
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
                                        ->dehydrated()
                                        ->extraAttributes(fn (Get $get): array => match ((string) ($get('confidence') ?? '')) {
                                            'low' => ['class' => 'fi-qo-low'],
                                            'medium' => ['class' => 'fi-qo-medium'],
                                            'none' => ['class' => 'fi-qo-none'],
                                            default => [],
                                        }),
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

                                            $stockLabel = $stock === null
                                                ? '—'
                                                : (CustomerVisibleStock::isCustomerViewer()
                                                    ? CustomerVisibleStock::itemsLabel((int) $stock)
                                                    : $stock);

                                            if ($size) {
                                                $meters = $amount * (float) $size;
                                                $detail = sprintf(
                                                    '%d rit × %s m = %s m · stock %s',
                                                    $amount,
                                                    rtrim(rtrim(number_format((float) $size, 2, '.', ''), '0'), '.'),
                                                    rtrim(rtrim(number_format($meters, 2, '.', ''), '0'), '.'),
                                                    $stockLabel,
                                                );
                                            } else {
                                                $detail = sprintf(
                                                    '%d rit · stock %s',
                                                    $amount,
                                                    $stockLabel,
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
                                        trim((string) ($get('warehouse_comment') ?? '')),
                                        filled($get('user_id') ?? null) ? (int) $get('user_id') : null,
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

                            Forms\Components\Textarea::make('warehouse_comment')
                                ->label('Comment')
                                ->rows(3)
                                ->maxLength(5000)
                                ->columnSpanFull(),
                        ])->columnSpan(1),
                    ]),
            ])
            ->fillForm(fn (): array => [
                'user_id' => $this->quickOrderCustomerId(),
                'raw_text' => (string) ($this->quickOrderDraft['raw_text'] ?? ''),
                'lines' => CustomerVisibleStock::isCustomerViewer()
                    ? CustomerVisibleStock::maskQuickOrderLines(
                        is_array($this->quickOrderDraft['lines'] ?? null)
                            ? $this->quickOrderDraft['lines']
                            : [],
                    )
                    : (is_array($this->quickOrderDraft['lines'] ?? null)
                        ? $this->quickOrderDraft['lines']
                        : []),
                'summary' => (string) ($this->quickOrderDraft['summary'] ?? ''),
                'warehouse_comment' => (string) (
                    $this->quickOrderDraft['warehouse_comment']
                    ?? $this->data['warehouse_comment']
                    ?? ''
                ),
            ])
            ->modalSubmitActionLabel('Add to order')
            ->extraModalFooterActions(fn (): array => $this->customerQuickOrderFooterActions())
            ->action(function (array $data): void {
                $this->applyQuickOrderFromModal($data);
            });
    }

    /**
     * @return list<Action>
     */
    protected function customerQuickOrderFooterActions(): array
    {
        if (! $this->canReserveFromCart()) {
            return [];
        }

        $actions = [];

        if ($this->customerCanActFromExpandedCart()) {
            $actions[] = Action::make('confirmOrderFromQuickOrder')
                ->label('Confirm order')
                ->action(function (): void {
                    if (! $this->applyQuickOrderFromModal($this->quickOrderModalData())) {
                        return;
                    }

                    $this->confirmCustomerOrderFromCart();
                });
        }

        $actions[] = Action::make('reserveFromQuickOrder')
            ->label('Reserve')
            ->color('gray')
            ->action(function (): void {
                if (! $this->applyQuickOrderFromModal($this->quickOrderModalData())) {
                    return;
                }

                if (! $this->cartHasReservableItems()) {
                    Notification::make()
                        ->title('Nothing to reserve')
                        ->body('Add items to the cart, then reserve.')
                        ->warning()
                        ->send();

                    return;
                }

                $this->reserveCustomerOrderFromCart();
            });

        return $actions;
    }

    /**
     * @return array<string, mixed>
     */
    protected function quickOrderModalData(): array
    {
        $parentIndex = 0;

        foreach ($this->getMountedActions() as $index => $action) {
            if ($action->getName() === 'quickOrder') {
                $parentIndex = $index;
                break;
            }
        }

        $state = $this->getMountedActionSchema($parentIndex)?->getRawState() ?? [];

        if ($state instanceof \Illuminate\Contracts\Support\Arrayable) {
            $state = $state->toArray();
        }

        return is_array($state) ? $state : [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function applyQuickOrderFromModal(array $data): bool
    {
        $rawText = (string) ($data['raw_text'] ?? '');
        $warehouseComment = trim((string) ($data['warehouse_comment'] ?? ''));
        $customerId = CustomerVisibleStock::isCustomerViewer()
            ? (int) auth()->id()
            : (filled($data['user_id'] ?? null) ? (int) $data['user_id'] : null);
        $parser = app(CargoQuickOrderParser::class);
        $lines = is_array($data['lines'] ?? null) ? $data['lines'] : [];

        if ($lines === [] && $rawText !== '') {
            $lines = $parser->parse($rawText, null);
            if (CustomerVisibleStock::isCustomerViewer()) {
                $lines = CustomerVisibleStock::maskQuickOrderLines($lines);
            }
        }

        $summary = $parser->summary($lines);
        $this->rememberQuickOrderDraft($rawText, $lines, $summary, $warehouseComment, $customerId);

        if ($customerId === null || $customerId <= 0) {
            Notification::make()
                ->title('Select a customer')
                ->body('Choose the customer for this order before adding items.')
                ->danger()
                ->send();

            return false;
        }

        $pending = $parser->unconfirmedSoftMatches($lines);
        if ($pending !== []) {
            Notification::make()
                ->title('Confirm soft matches first')
                ->body(count($pending).' line(s) need the Confirm toggle (orange/red).')
                ->danger()
                ->send();

            return false;
        }

        $this->data['user_id'] = $customerId;
        $this->applyQuickOrderLines($lines);
        $this->data['warehouse_comment'] = $warehouseComment !== '' ? $warehouseComment : null;
        $this->orderCartOpen = $this->orderCartCount() > 0;

        if ($this->orderCartCount() === 0) {
            Notification::make()
                ->title('No items to add')
                ->body('Process the order text first, then confirm or reserve.')
                ->warning()
                ->send();

            return false;
        }

        return true;
    }

    public function expandOrderCartAction(): Action
    {
        return Action::make('expandOrderCart')
            ->label('Expand cart')
            ->modalHeading('Order cart')
            ->modalDescription(fn (): string => $this->orderCartModalDescription())
            ->modalWidth('7xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->extraAttributes([
                'class' => 'hidden',
                'style' => 'display:none !important',
            ])
            ->modalContent(fn (): ViewContract => view(
                'filament.admin.components.cargo-order-cart-expanded',
                [
                    'items' => $this->orderCartExpandedItems,
                    'customerStock' => CustomerVisibleStock::isCustomerViewer(),
                    'canAddLine' => true,
                    'addLineField' => true,
                ],
            ))
            ->extraModalFooterActions(fn (): array => [
                ...$this->customerExpandedCartFooterActions(),
                ...$this->customerPendingCartFooterActions(),
            ]);
    }

    /**
     * @return list<Action>
     */
    protected function customerExpandedCartFooterActions(): array
    {
        if ($this->customerCanActFromExpandedCart()) {
            return [
                $this->confirmOrderFromCartAction(hidden: false)->label('Confirm order'),
                $this->reserveFromCartAction(hidden: false),
            ];
        }

        if ($this->staffCanReserveFromCart()) {
            return [
                $this->reserveFromCartAction(hidden: false),
            ];
        }

        return [];
    }

    public function confirmOrderFromCartAction(bool $hidden = true): Action
    {
        $action = Action::make('confirmOrderFromCart')
            ->label('Order')
            ->modalHeading('Submit order')
            ->modalDescription('Review the package summary, add a comment if needed, then confirm.')
            ->modalSubmitActionLabel('Confirm')
            ->schema(fn (): array => $this->customerSubmitOrderModalSchema())
            ->fillForm(fn (): array => $this->customerSubmitCommentFill())
            ->disabled(fn (): bool => $this->orderCartCount() === 0)
            ->visible(fn (): bool => $this->customerCanActFromExpandedCart())
            ->action(function (array $data): void {
                if (! $this->customerCanActFromExpandedCart()) {
                    return;
                }

                $this->applyCustomerSubmitComment($data);
                $this->confirmCustomerOrderFromCart();
            });

        if ($hidden) {
            $action->extraAttributes([
                'class' => 'hidden',
                'style' => 'display:none !important',
            ]);
        }

        return $action;
    }

    public function reserveFromCartAction(bool $hidden = true): Action
    {
        $action = Action::make('reserveFromCart')
            ->label('Reserve')
            ->color('gray')
            ->modalHeading('Reserve')
            ->modalDescription(fn (): HtmlString => $this->reservationHoldModalDescription())
            ->modalSubmitActionLabel('Confirm')
            ->schema(fn (): array => $this->customerMakeReservationModalSchema())
            ->fillForm(fn (): array => $this->customerSubmitCommentFill())
            ->disabled(fn (): bool => ! $this->cartHasReservableItems())
            ->visible(fn (): bool => $this->canReserveFromCart())
            ->action(function (array $data): void {
                if (! $this->canReserveFromCart()) {
                    return;
                }

                $this->applyCustomerSubmitComment($data);
                $this->reserveCustomerOrderFromCart();
            });

        if ($hidden) {
            $action->extraAttributes([
                'class' => 'hidden',
                'style' => 'display:none !important',
            ]);
        }

        return $action;
    }

    public function customerCanSubmitFromCart(): bool
    {
        return $this->customerCanActFromExpandedCart();
    }

    protected function customerCanActFromExpandedCart(): bool
    {
        if (! CustomerVisibleStock::isCustomerViewer()) {
            return false;
        }

        if ($this instanceof CreateRecord) {
            return true;
        }

        if ($this instanceof EditRecord) {
            $record = $this->getRecord();

            return $record instanceof Order && $record->status === OrderStatus::Draft;
        }

        return false;
    }

    public function staffCanReserveFromCart(): bool
    {
        return $this instanceof \App\Filament\Admin\Resources\Orders\Pages\CreateOrder
            && ! CustomerVisibleStock::isCustomerViewer();
    }

    public function canReserveFromCart(): bool
    {
        return $this->customerCanActFromExpandedCart() || $this->staffCanReserveFromCart();
    }

    /**
     * @return list<Action>
     */
    protected function customerPendingCartFooterActions(): array
    {
        $order = $this->expandedCartOrder();

        if (! CustomerVisibleStock::isCustomerViewer()
            || ! $order instanceof Order
            || $order->status !== OrderStatus::Pending
            || ! $order->isCustomerEditable()) {
            return [];
        }

        return [
            Action::make('savePendingOrderFromCart')
                ->label('Save')
                ->disabled(fn (): bool => $this->orderCartCount() === 0)
                ->action(function (): void {
                    $this->savePendingOrderFromCart();
                }),
        ];
    }

    public function savePendingOrderFromCart(): void
    {
        $order = $this->expandedCartOrder();

        if (! $order instanceof Order
            || $order->status !== OrderStatus::Pending
            || ! $order->isCustomerEditable()
            || (int) $order->user_id !== (int) auth()->id()) {
            Notification::make()
                ->title('This order can no longer be edited')
                ->warning()
                ->send();

            return;
        }

        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];

        $result = app(ReservationService::class)->finalizeCustomerSubmission($order, $amounts);

        if ($result['order'] === null && $result['reservation'] !== null) {
            Notification::make()
                ->title('Reservation created')
                ->body('We will email you when the products are in stock.')
                ->success()
                ->send();

            $this->redirect(\App\Filament\Customer\Resources\Reservations\ReservationResource::getUrl('index'));

            return;
        }

        Notification::make()
            ->title('Order updated')
            ->body('Order #'.$order->id.' is still pending. You can edit it until the edit window ends.')
            ->success()
            ->send();

        if ($this instanceof \App\Filament\Customer\Resources\Orders\Pages\EditOrder && $this->quickCartOnly) {
            $this->redirect(\App\Filament\Customer\Resources\Orders\OrderResource::getUrl('index'));

            return;
        }

        $this->unmountAction();
    }

    protected function confirmCustomerOrderFromCart(): void
    {
        if ($this instanceof \App\Filament\Customer\Resources\Orders\Pages\CreateOrder) {
            $this->saveAsDraft = false;
            $this->makeReservation = false;
            $this->create();

            return;
        }

        if ($this instanceof \App\Filament\Customer\Resources\Orders\Pages\EditOrder) {
            $this->submitDraftOrder();
        }
    }

    protected function reserveCustomerOrderFromCart(): void
    {
        if ($this instanceof \App\Filament\Customer\Resources\Orders\Pages\CreateOrder) {
            $this->makeReservation = true;
            $this->saveAsDraft = true;
            $this->create();

            return;
        }

        if ($this instanceof \App\Filament\Customer\Resources\Orders\Pages\EditOrder) {
            $this->makeReservationFromDraft();

            return;
        }

        if ($this instanceof \App\Filament\Admin\Resources\Orders\Pages\CreateOrder) {
            $this->makeReservation = true;
            $this->saveAsDraft = true;
            $this->create();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    protected function rememberQuickOrderDraft(
        string $rawText,
        array $lines,
        string $summary,
        string $warehouseComment = '',
        ?int $userId = null,
    ): void {
        $this->quickOrderDraft = [
            'raw_text' => $rawText,
            'lines' => array_values($lines),
            'summary' => $summary,
            'warehouse_comment' => $warehouseComment,
            'user_id' => $userId ?? $this->quickOrderCustomerId(),
        ];

        $this->persistOrderCreateDraft(force: true);
    }

    protected function shouldPersistOrderCreateDraft(): bool
    {
        return $this instanceof CreateRecord;
    }

    public function persistOrderCreateDraft(bool $force = false): void
    {
        if (! $this->shouldPersistOrderCreateDraft()) {
            return;
        }

        $now = microtime(true);
        if (
            ! $force
            && $this->orderCreateDraftPersistedAt !== null
            && ($now - $this->orderCreateDraftPersistedAt) < 0.75
        ) {
            return;
        }

        /** @var User|null $user */
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        OrderCreateDraft::save($user, [
            'form' => [
                'user_id' => $this->data['user_id'] ?? null,
                'status' => $this->data['status'] ?? null,
                'package_id' => $this->data['package_id'] ?? null,
                'pallet_count' => $this->data['pallet_count'] ?? null,
                'shipping_cost' => $this->data['shipping_cost'] ?? null,
                'warehouse_comment' => $this->data['warehouse_comment'] ?? null,
                'order_amounts' => is_array($this->data['order_amounts'] ?? null)
                    ? $this->data['order_amounts']
                    : [],
            ],
            'quick_order' => $this->quickOrderDraft,
            'order_cart_open' => $this->orderCartOpen,
        ]);

        $this->orderCreateDraftPersistedAt = $now;
    }

    protected function restoreOrderCreateDraft(): bool
    {
        if (! $this->shouldPersistOrderCreateDraft()) {
            return false;
        }

        /** @var User|null $user */
        $user = auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        $draft = OrderCreateDraft::forUser($user);
        if ($draft === null) {
            return false;
        }

        foreach ($draft['form'] as $key => $value) {
            if ($value === null || $value === [] || $value === '') {
                continue;
            }

            $this->data[$key] = $value;
        }

        $this->quickOrderDraft = [
            'raw_text' => (string) ($draft['quick_order']['raw_text'] ?? ''),
            'lines' => is_array($draft['quick_order']['lines'] ?? null)
                ? $draft['quick_order']['lines']
                : [],
            'summary' => (string) ($draft['quick_order']['summary'] ?? ''),
            'warehouse_comment' => (string) ($draft['quick_order']['warehouse_comment'] ?? ''),
            'user_id' => $draft['quick_order']['user_id'] ?? null,
        ];
        $this->orderCartOpen = (bool) ($draft['order_cart_open'] ?? false)
            || $this->orderCartCount() > 0;
        $this->orderCreateDraftRestored = true;
        $this->form->fill($this->data);

        return true;
    }

    public function clearOrderCreateDraft(bool $notify = true): void
    {
        /** @var User|null $user */
        $user = auth()->user();
        if ($user instanceof User) {
            OrderCreateDraft::clear($user);
        }

        $this->quickOrderDraft = [
            'raw_text' => '',
            'lines' => [],
            'summary' => '',
            'warehouse_comment' => '',
            'user_id' => null,
        ];
        $this->orderCreateDraftRestored = false;
        $this->orderCreateDraftPersistedAt = null;

        if ($notify) {
            Notification::make()
                ->title('Order draft cleared')
                ->success()
                ->send();
        }
    }

    public function clearOrderCreateDraftAction(): Action
    {
        return Action::make('clearOrderCreateDraft')
            ->label('Clear draft')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Clear unfinished order draft?')
            ->modalDescription('Removes the saved draft for this create form (cart, quick-order paste, and comments).')
            ->visible(fn (): bool => $this->shouldPersistOrderCreateDraft()
                && (
                    $this->orderCreateDraftRestored
                    || $this->orderCartCount() > 0
                    || trim((string) ($this->quickOrderDraft['raw_text'] ?? '')) !== ''
                    || (is_array($this->quickOrderDraft['lines'] ?? null) && $this->quickOrderDraft['lines'] !== [])
                ))
            ->action(function (): void {
                $this->clearOrderCart();
                $this->data['warehouse_comment'] = null;
                $this->clearOrderCreateDraft();
                $this->form->fill($this->data);
            });
    }

    protected function quickOrderCustomerId(): ?int
    {
        if (CustomerVisibleStock::isCustomerViewer()) {
            $customerId = (int) auth()->id();

            return $customerId > 0 ? $customerId : null;
        }

        $draftId = $this->quickOrderDraft['user_id'] ?? null;
        if (filled($draftId)) {
            return (int) $draftId;
        }

        $userId = $this->data['user_id'] ?? null;
        if (blank($userId)) {
            $userId = $this->form->getRawState()['user_id'] ?? null;
        }

        return filled($userId) ? (int) $userId : null;
    }

    /**
     * @return array<int|string, string>
     */
    protected function quickOrderCustomerOptions(string $search = ''): array
    {
        $term = trim($search);

        $query = User::query()
            ->role(User::ROLE_CUSTOMER)
            ->orderByRaw('COALESCE(NULLIF(company_name, ""), name) asc')
            ->limit(40);

        if ($term !== '') {
            $like = '%'.$term.'%';
            $query->where(function (Builder $builder) use ($like): void {
                $builder
                    ->where('company_name', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhere('surname', 'like', $like)
                    ->orWhere('email', 'like', $like);
            });
        }

        return $query
            ->get()
            ->mapWithKeys(fn (User $customer): array => [
                $customer->getKey() => OrderResource::formatCustomerOptionLabel($customer),
            ])
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    protected function applyQuickOrderLines(array $lines): void
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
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

            $amount = $this->clampCustomerOrderAmount($productId, $amount);
            if ($amount <= 0) {
                $skipped++;

                continue;
            }

            $key = (string) $productId;
            $amounts[$key] = $amount;
            $updated[] = [
                'productId' => $productId,
                'amount' => $amount,
            ];
            $added++;
        }

        $this->data['order_amounts'] = $amounts;
        $this->persistOrderCreateDraft(force: true);

        Notification::make()
            ->title($added > 0 ? 'Quick order applied' : 'Nothing applied')
            ->body(sprintf('Updated %d line(s)%s.', $added, $skipped > 0 ? ", skipped {$skipped}" : ''))
            ->{$added > 0 ? 'success' : 'warning'}()
            ->send();

        if ($updated !== []) {
            $this->dispatch('order-amounts-batch-synced', items: $updated);
        }

        $this->dispatch('order-amounts-changed');
    }

    #[Renderless]
    public function toggleOrderCart(): void
    {
        $this->orderCartOpen = ! $this->orderCartOpen;
    }

    #[Renderless]
    public function onOrderAmountInputUpdated(int $productId, int $amount): void
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];
        $amount = $this->clampCustomerOrderAmount($productId, $amount);
        $amounts[(string) $productId] = $amount;
        $this->data['order_amounts'] = $amounts;
        $this->persistOrderCreateDraft();

        if ($this->orderCartCount() > 0) {
            $this->orderCartOpen = true;
        }

        $this->dispatch('order-amount-synced', productId: $productId, amount: $amount);
        $this->dispatch('order-amounts-changed');
    }

    #[Renderless]
    public function updateOrderCartAmount(int $productId, mixed $amount = null): void
    {
        $qty = $this->clampCustomerOrderAmount($productId, (int) $amount);
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];
        $amounts[(string) $productId] = $qty;
        $this->data['order_amounts'] = $amounts;
        $this->persistOrderCreateDraft();

        if ($qty === 0 && $this->orderCartCount() === 0) {
            $this->orderCartOpen = false;
        }

        $this->dispatch('order-amount-synced', productId: $productId, amount: $qty);
        $this->dispatch('order-amounts-changed');
    }

    #[Renderless]
    public function removeOrderCartItem(int $productId): void
    {
        $this->updateOrderCartAmount($productId, 0);
    }

    public function updateExpandedCartAmount(int $productId, mixed $amount = null): void
    {
        $this->updateOrderCartAmount($productId, $amount);

        if ($this->orderCartCount() === 0) {
            $this->unmountAction();
        }
    }

    public function updateExpandedCartMeters(int $productId, mixed $meters = null): void
    {
        $product = Product::query()->find($productId);
        $size = $product?->sizeMeters();
        $meterQty = max(0, (float) $meters);
        $rolls = $size !== null && $size > 0
            ? (int) round($meterQty / $size)
            : (int) round($meterQty);

        $this->updateExpandedCartAmount($productId, $rolls);
    }

    public function toggleExpandedCartItem(int $productId): void
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];
        $current = (int) ($amounts[(string) $productId] ?? $amounts[$productId] ?? 0);

        $this->updateExpandedCartAmount($productId, $current > 0 ? 0 : 1);
    }

    public function removeExpandedCartItem(int $productId): void
    {
        $this->updateExpandedCartAmount($productId, 0);
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    #[Renderless]
    public function searchExpandedCartProducts(string $search): array
    {
        $viewer = auth()->user();
        $term = trim($search);

        $query = Product::query()
            ->with(['color.collection', 'productType'])
            ->where(function (Builder $builder) use ($viewer): void {
                $builder
                    ->whereHas(
                        'color.collection',
                        fn (Builder $collectionQuery) => $collectionQuery->visibleTo($viewer instanceof User ? $viewer : null),
                    )
                    ->orWhere(fn (Builder $catalogQuery) => $catalogQuery->catalog());
            })
            ->orderBy('product_code')
            ->limit(80);

        if ($term !== '') {
            $like = '%'.$term.'%';
            $query->where(function (Builder $builder) use ($like): void {
                $builder
                    ->where('product_code', 'like', $like)
                    ->orWhere('alternative_code', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhereHas('color', function (Builder $colorQuery) use ($like): void {
                        $colorQuery
                            ->where('color_code', 'like', $like)
                            ->orWhere('color_name', 'like', $like)
                            ->orWhereHas('collection', fn (Builder $collectionQuery) => $collectionQuery->where('name', 'like', $like));
                    });
            });
        }

        $products = $query->get();
        $upcoming = UpcomingStock::byProductIds($products->pluck('id')->all());
        $order = $this->expandedCartOrder();

        return $products
            ->filter(function (Product $product) use ($upcoming, $order): bool {
                $productId = (int) $product->getKey();

                return $this->expandedCartMaxAmount($product, (int) ($upcoming[$productId]['amount'] ?? 0), $order) > 0;
            })
            ->take(40)
            ->map(fn (Product $product): array => [
                'id' => (int) $product->getKey(),
                'label' => $this->expandedCartProductOptionLabel($product),
            ])
            ->values()
            ->all();
    }

    public function addExpandedCartProductFromSearch(int $productId): void
    {
        $product = Product::query()->with(['color.collection', 'productType'])->find($productId);

        if (! $product instanceof Product || ! $this->expandedCartProductIsOrderable($product)) {
            Notification::make()
                ->title('Product not found')
                ->danger()
                ->send();

            return;
        }

        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];
        $current = (int) ($amounts[(string) $productId] ?? $amounts[$productId] ?? 0);
        $upcoming = UpcomingStock::byProductIds([$productId]);
        $max = $this->expandedCartMaxAmount(
            $product,
            (int) ($upcoming[$productId]['amount'] ?? 0),
            $this->expandedCartOrder(),
        );

        if ($max <= 0 || $current >= $max) {
            Notification::make()
                ->title('No more available')
                ->warning()
                ->send();

            return;
        }

        $this->updateOrderCartAmount($productId, $current + 1);
    }

    protected function expandedCartOrder(): ?Order
    {
        if (! $this instanceof EditRecord) {
            return null;
        }

        $record = $this->getRecord();

        return $record instanceof Order ? $record : null;
    }

    protected function expandedCartMaxAmount(Product $product, int $upcomingAmount, ?Order $order): int
    {
        $max = OrderResource::availableOrderAmount(
            $product,
            $upcomingAmount,
            OrderResource::reservedAmountOnOrder($order, (int) $product->getKey()),
        );

        return CustomerVisibleStock::isCustomerViewer()
            ? CustomerVisibleStock::orderableItems($max)
            : $max;
    }

    protected function clampCustomerOrderAmount(int $productId, int $amount): int
    {
        $amount = max(0, $amount);

        if ($amount === 0 || ! CustomerVisibleStock::isCustomerViewer()) {
            return $amount;
        }

        $product = Product::query()->find($productId);
        if (! $product instanceof Product) {
            return 0;
        }

        $upcoming = UpcomingStock::byProductIds([$productId]);

        return min($amount, $this->expandedCartMaxAmount(
            $product,
            (int) ($upcoming[$productId]['amount'] ?? 0),
            $this->expandedCartOrder(),
        ));
    }

    protected function expandedCartProductIsOrderable(Product $product): bool
    {
        if ($product->isCatalog()) {
            return true;
        }

        $viewer = auth()->user();
        $collection = $product->color?->collection;

        if (! $collection instanceof Collection) {
            return false;
        }

        return Collection::query()
            ->whereKey($collection->getKey())
            ->visibleTo($viewer instanceof User ? $viewer : null)
            ->exists();
    }

    protected function expandedCartProductOptionLabel(Product $product): string
    {
        if ($product->isCatalog()) {
            $name = trim((string) ($product->name ?: $product->oldSystemCode()));

            return $name !== '' ? $name : (string) $product->getKey();
        }

        $code = trim($product->oldSystemCode());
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

    #[Renderless]
    public function clearOrderCart(): void
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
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

        $this->data['order_amounts'] = $amounts;
        $this->orderCartOpen = false;
        $this->persistOrderCreateDraft(force: true);

        if ($cleared !== []) {
            $this->dispatch('order-amounts-batch-synced', items: $cleared);
        }

        $this->dispatch('order-amounts-changed');
    }

    public function orderCartCount(): int
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];

        return collect($amounts)
            ->filter(fn ($amount): bool => (int) $amount > 0)
            ->count();
    }

    public function orderCartPalletCount(): int
    {
        if (CustomerVisibleStock::isCustomerViewer()) {
            return (int) $this->customerOrderPackageCounts()['palletes'];
        }

        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];
        $packages = (int) collect($amounts)->sum(fn ($amount): int => max(0, (int) $amount));

        if ($packages <= 0) {
            return 0;
        }

        $packageId = OrderResource::packageIdFromAmounts($amounts);
        $package = filled($packageId) ? Package::query()->find($packageId) : null;
        $itemsOnPalette = OrderPackageCalculator::resolveItemsOnPalette($package);

        return max(1, (int) ceil($packages / max(1, $itemsOnPalette)));
    }

    public function orderCartModalDescription(): string
    {
        $items = $this->orderCartCount();
        $pallets = $this->orderCartPalletCount();
        $palletLabel = $pallets === 1 ? 'pallet' : 'pallets';

        return $items.' item(s) · '.$pallets.' '.$palletLabel.' on this order';
    }

    /**
     * @return array{packages: int, palletes: int, reserve: int}
     */
    public function customerOrderPackageCounts(): array
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];
        return OrderResource::customerPackageCountsFromAmounts($amounts, $this->expandedCartOrder());
    }

    public function customerOrderItemsOnPalette(): int
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];
        $packageId = OrderResource::packageIdFromAmounts($amounts);
        $package = filled($packageId) ? Package::query()->find($packageId) : null;

        return OrderPackageCalculator::resolveItemsOnPalette($package);
    }

    /**
     * @return array<int, mixed>
     */
    protected function customerSubmitOrderModalSchema(): array
    {
        return [
            View::make('filament.admin.components.customer-order-submit-summary')
                ->viewData(fn (): array => $this->customerOrderPackageCounts()),
            Forms\Components\Textarea::make('warehouse_comment')
                ->label('Comment')
                ->rows(3)
                ->maxLength(5000),
        ];
    }

    protected function reservationHoldModalDescription(): HtmlString
    {
        return new HtmlString('Reservations are valid for <strong>7 days</strong>');
    }

    /**
     * @return array<int, mixed>
     */
    protected function customerMakeReservationModalSchema(): array
    {
        return [
            View::make('filament.admin.components.customer-reservation-summary')
                ->viewData(fn (): array => [
                    'items' => $this->customerReservableItemCount(),
                ]),
            Forms\Components\Textarea::make('warehouse_comment')
                ->label('Comment')
                ->rows(3)
                ->maxLength(5000),
        ];
    }

    public function cartHasReservableItems(): bool
    {
        return $this->customerReservableItemCount() > 0;
    }

    public function cartHasReservableUpcoming(): bool
    {
        return $this->cartHasReservableItems();
    }

    protected function customerReservableItemCount(): int
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];

        return (int) array_sum(app(ReservationService::class)->reservableAmounts($amounts));
    }

    /**
     * @return array{warehouse_comment: string}
     */
    protected function customerSubmitCommentFill(): array
    {
        return [
            'warehouse_comment' => (string) ($this->data['warehouse_comment'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function applyCustomerSubmitComment(array $data): void
    {
        $comment = trim((string) ($data['warehouse_comment'] ?? ''));
        $this->data['warehouse_comment'] = $comment !== '' ? $comment : null;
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
        return $this->buildOrderCartItems();
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function buildOrderCartItems(): array
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : [];

        $ids = collect($amounts)
            ->filter(fn ($amount): bool => (int) $amount > 0)
            ->keys()
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        $products = Product::query()
            ->with(['color.collection', 'productType'])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $onOrderRolls = $this->upcomingOnOrderRollsByProductIds($ids);
        $colorStockMetersById = OrderResource::colorStockMetersByColorId(
            $products->all(),
        );

        $items = [];

        foreach ($ids as $productId) {
            $product = $products->get($productId);
            if ($product === null) {
                continue;
            }

            $collection = $product->isCatalog()
                ? ($product->productType?->name ?? 'Catalog')
                : $product->color?->collection?->name;
            $colorCode = trim((string) ($product->color?->color_code ?? ''));
            $colorName = trim((string) ($product->color?->color_name ?? ($product->isCatalog() ? $product->name : '')));
            $color = trim(implode(' ', array_filter([$colorCode, $colorName])));
            $size = $product->sizeMeters();
            $stockMeters = $product->stockMeters();
            $colorId = (int) ($product->color_id ?? 0);
            $recommended = (int) ($product->color?->recommended_stock ?? 0);
            $colorStockMeters = $colorId > 0
                ? (float) ($colorStockMetersById[$colorId] ?? $stockMeters)
                : $stockMeters;
            $rollsOnOrder = (int) ($onOrderRolls[$productId] ?? 0);
            $onOrderMeters = $size !== null && $size > 0
                ? $rollsOnOrder * $size
                : (float) $rollsOnOrder;
            $max = $this->expandedCartMaxAmount(
                $product,
                $rollsOnOrder,
                $this->expandedCartOrder(),
            );

            $items[] = [
                'product_id' => $productId,
                'max' => $max,
                'code' => (string) ($product->alternative_code ?: $product->product_code ?: $productId),
                'label' => trim(implode(' · ', array_filter([
                    $collection,
                    $color !== '' ? $color : null,
                    $size ? $size.' m' : null,
                ]))),
                'description' => trim(implode(' ', array_filter([
                    $collection,
                    $colorCode !== '' && $colorName !== '' ? $colorCode.'-'.$colorName : ($color !== '' ? $color : null),
                ]))),
                'amount' => min(
                    (int) ($amounts[(string) $productId] ?? $amounts[$productId] ?? 0),
                    $max,
                ),
                'size_meters' => $size,
                'stock' => (int) $product->current_amount,
                'stock_meters' => $stockMeters,
                'color_stock_meters' => $colorStockMeters,
                'recommended_meters' => CustomerVisibleStock::isCustomerViewer() ? 0 : $recommended,
                'is_low_stock' => ! CustomerVisibleStock::isCustomerViewer() && $recommended > 0 && $colorStockMeters < $recommended,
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
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    protected function upcomingOnOrderRollsByProductIds(array $productIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if ($ids === []) {
            return [];
        }

        return UpcomingStock::amountsByProductIds($ids);
    }

    protected function orderPageContent(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFormContentComponent(),
                View::make('filament.admin.components.order-order-cart'),
            ]);
    }
}
