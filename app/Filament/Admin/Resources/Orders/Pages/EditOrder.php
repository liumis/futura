<?php

namespace App\Filament\Admin\Resources\Orders\Pages;

use App\Enums\ActivityLogEvent;
use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\Concerns\HandlesOrderQuickOrder;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\FulfillmentOrderMailer;
use App\Services\OrderInvoiceCreator;
use App\Services\OrderPackageCalculator;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class EditOrder extends EditRecord
{
    use HandlesOrderQuickOrder;

    protected static string $resource = OrderResource::class;

    protected bool $sendEmailAfterSave = false;

    protected ?string $pendingEmailBody = null;

    protected ?string $pendingEmailSubject = null;

    /**
     * Shown inside the Email to warehouse modal until the user closes it.
     *
     * @var array{ok: bool, title: string, body: string}|null
     */
    public ?array $warehouseEmailResult = null;

    /**
     * @return array<Action | ActionGroup>
     */
    protected function buildHeaderActions(): array
    {
        return [
            $this->quickOrderAction(),
            $this->expandOrderCartAction(),
            ...$this->invoiceLanguageHeaderActions(),
            Action::make('summary')
                ->label(fn (): string => 'Summary ('.$this->summaryRollCount().')')
                ->icon('heroicon-o-table-cells')
                ->color('gray')
                ->modalHeading(fn (): string => 'Order #'.$this->record->id.' summary')
                ->modalDescription('Edit quantities inline, add comments, remove lines, or add a product. Changes stay on the form until you Save.')
                ->modalContent(fn (): ViewContract => view(
                    'filament.admin.components.order-summary-editor',
                    ['order' => $this->summaryOrderFromForm()],
                ))
                ->schema([
                    Forms\Components\Select::make('summary_add_product_id')
                        ->label('Add product')
                        ->placeholder('Search by code, alternative code, or color…')
                        ->searchable()
                        ->preload(false)
                        ->native(false)
                        ->getSearchResultsUsing(fn (string $search): array => $this->summaryProductOptions($search))
                        ->getOptionLabelUsing(fn ($value): ?string => $this->summaryProductLabel($value))
                        ->live()
                        ->afterStateUpdated(function ($state, Set $set): void {
                            if (! filled($state)) {
                                return;
                            }

                            $this->addSummaryProduct((int) $state);
                            $set('summary_add_product_id', null);
                        })
                        ->columnSpanFull(),
                    Forms\Components\Textarea::make('warehouse_comment')
                        ->label('Warehouse comment')
                        ->rows(2)
                        ->helperText('General comment for the warehouse email / order.')
                        ->live(onBlur: true)
                        ->afterStateUpdated(function ($state): void {
                            $this->data['warehouse_comment'] = filled($state) ? trim((string) $state) : null;
                        })
                        ->columnSpanFull(),
                ])
                ->fillForm(fn (): array => [
                    'summary_add_product_id' => null,
                    'warehouse_comment' => $this->data['warehouse_comment']
                        ?? $this->record->warehouse_comment
                        ?? null,
                ])
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->modalWidth('7xl'),
            Action::make('emailToWarehouse')
                ->label('Email to warehouse')
                ->icon('heroicon-o-envelope')
                ->color(function (): string {
                    /** @var Order $order */
                    $order = $this->record;

                    return $order->warehouse_email_sent_at ? 'success' : 'gray';
                })
                ->tooltip(function (): ?string {
                    /** @var Order $order */
                    $order = $this->record;

                    return $order->warehouseEmailSentTooltip();
                })
                ->modalHeading('Email to warehouse?')
                ->modalDescription('Review subject and preview, add extra To/CC if needed, then confirm send. After send, the result stays here until you close the modal.')
                ->closeModalByClickingAway(false)
                ->schema([
                    Forms\Components\Placeholder::make('send_result')
                        ->hiddenLabel()
                        ->content(fn (): HtmlString => $this->warehouseEmailResultHtml())
                        ->visible(fn (): bool => $this->warehouseEmailResult !== null)
                        ->columnSpanFull(),
                    Forms\Components\TextInput::make('to_emails')
                        ->label('To')
                        ->helperText('Comma-separated. Default is the fulfillment warehouse address from Shipping settings.')
                        ->required()
                        ->columnSpanFull(),
                    Forms\Components\TextInput::make('cc_emails')
                        ->label('CC')
                        ->helperText('Comma-separated. Defaults from Shipping settings; add more as needed.')
                        ->columnSpanFull(),
                    Forms\Components\TextInput::make('email_subject')
                        ->label('Subject')
                        ->helperText('Template subject + company name + order id (editable).')
                        ->required()
                        ->maxLength(500)
                        ->columnSpanFull(),
                    Forms\Components\Textarea::make('email_body')
                        ->label('Email preview')
                        ->rows(14)
                        ->required()
                        ->extraInputAttributes([
                            'style' => 'font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; white-space: pre;',
                        ])
                        ->columnSpanFull(),
                ])
                ->fillForm(function (): array {
                    $this->warehouseEmailResult = null;

                    return [
                        'to_emails' => implode(', ', FulfillmentOrderMailer::defaultToEmails()),
                        'cc_emails' => implode(', ', FulfillmentOrderMailer::defaultCcEmails()),
                        'email_subject' => FulfillmentOrderMailer::defaultSubject(
                            (int) $this->record->getKey(),
                            $this->resolveFormCustomer(),
                        ),
                        'email_body' => $this->buildEmailPreviewFromForm(),
                    ];
                })
                ->modalSubmitActionLabel(fn (): string => $this->warehouseEmailResult !== null && ($this->warehouseEmailResult['ok'] ?? false)
                    ? 'Send again'
                    : 'Send email')
                ->modalCancelActionLabel('Close')
                ->visible(fn (): bool => ! (auth()->user()?->hasRole('customer') ?? false))
                ->action(function (array $data, Action $action): void {
                    $to = FulfillmentOrderMailer::normalizeEmails($data['to_emails'] ?? '');
                    $cc = FulfillmentOrderMailer::normalizeEmails($data['cc_emails'] ?? '');
                    $subject = filled($data['email_subject'] ?? null) ? trim((string) $data['email_subject']) : null;

                    try {
                        $orderForMail = $this->record->fresh(['orderItems.product.color.collection', 'user', 'package']);
                        if (! $orderForMail instanceof Order) {
                            throw new \RuntimeException('Order could not be reloaded for email.');
                        }

                        FulfillmentOrderMailer::send(
                            $orderForMail,
                            $data['email_body'] ?? null,
                            OrderResource::normalizeAmounts(
                                is_array($this->data['order_amounts'] ?? null)
                                    ? $this->data['order_amounts']
                                    : [],
                            ),
                            $to,
                            $cc,
                            $subject,
                        );

                        $this->record->refresh();

                        $toLabel = implode(', ', $to);
                        $ccLabel = $cc === [] ? null : implode(', ', $cc);

                        $this->warehouseEmailResult = [
                            'ok' => true,
                            'title' => 'Email sent',
                            'body' => 'Sent to '.$toLabel
                                .($ccLabel !== null ? ' (CC: '.$ccLabel.')' : '')
                                .'. Close this dialog when you are done.',
                        ];
                    } catch (\Throwable $exception) {
                        $this->warehouseEmailResult = [
                            'ok' => false,
                            'title' => 'Email was not sent',
                            'body' => $exception->getMessage(),
                        ];
                    }

                    // Keep the modal open so success/error stays visible until Close / X.
                    $action->halt();
                }),
            ...parent::buildHeaderActions(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $this->orderPageContent($schema);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $amounts = [];
        $notes = [];
        $this->record->loadMissing('orderItems');
        foreach ($this->record->orderItems as $item) {
            $amounts[(string) $item->product_id] = $item->amount;
            $notes[(string) $item->product_id] = (string) ($item->notes ?? '');
        }
        $data['order_amounts'] = $amounts;
        $data['order_notes'] = $notes;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (auth()->user()?->hasRole('customer')) {
            unset($data['status']);
            $data['user_id'] = auth()->id();
        }

        if (array_key_exists('pallet_count', $data)) {
            if (! filled($data['pallet_count'])) {
                $data['pallet_count'] = null;
            } else {
                $data['pallet_count'] = max(1, (int) $data['pallet_count']);
            }
        }

        return OrderResource::normalizeCustomerCourierData($data);
    }

    public function confirmOrderApprovalAction(): Action
    {
        return Action::make('confirmOrderApproval')
            ->modalHeading('Confirm order')
            ->modalDescription('Review the fulfillment email and choose how to confirm the order.')
            ->schema([
                Forms\Components\TextInput::make('email_subject')
                    ->label('Subject')
                    ->helperText('Template subject + company name + order id (editable).')
                    ->maxLength(500)
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('email_body')
                    ->label('Email preview')
                    ->rows(14)
                    ->extraInputAttributes([
                        'style' => 'font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; white-space: pre;',
                    ])
                    ->columnSpanFull(),
            ])
            ->fillForm(fn (): array => [
                'email_subject' => FulfillmentOrderMailer::defaultSubject(
                    (int) $this->record->getKey(),
                    $this->resolveFormCustomer(),
                ),
                'email_body' => $this->buildEmailPreviewFromForm(),
            ])
            ->modalSubmitActionLabel('Confirm')
            ->extraModalFooterActions(fn (Action $action): array => [
                $action->makeModalSubmitAction('confirmAndSendEmail', arguments: ['sendEmail' => true])
                    ->label('Confirm and send email')
                    ->color('success'),
            ])
            ->action(function (array $data, array $arguments): void {
                $this->pendingEmailBody = $data['email_body'] ?? null;
                $this->pendingEmailSubject = filled($data['email_subject'] ?? null)
                    ? trim((string) $data['email_subject'])
                    : null;
                $this->sendEmailAfterSave = (bool) ($arguments['sendEmail'] ?? false);
                $this->save();
            });
    }

    /**
     * Build a transient order snapshot for the summary modal, including unsaved form quantities/shipping.
     */
    protected function summaryOrderFromForm(): Order
    {
        $order = $this->record->fresh([
            'orderItems.product.productType',
            'orderItems.product.color.collection',
            'user',
            'package',
            'invoices',
        ]);
        if (! $order instanceof Order) {
            throw new \RuntimeException('Order could not be reloaded for summary.');
        }

        $data = $this->form->getRawState();
        $amounts = OrderResource::normalizeAmounts(
            is_array($this->data['order_amounts'] ?? null)
                ? $this->data['order_amounts']
                : (is_array($data['order_amounts'] ?? null) ? $data['order_amounts'] : []),
        );
        $notes = is_array($this->data['order_notes'] ?? null)
            ? $this->data['order_notes']
            : (is_array($data['order_notes'] ?? null) ? $data['order_notes'] : []);

        if ($amounts !== []) {
            $products = Product::query()
                ->with(['productType', 'color.collection'])
                ->whereIn('id', array_keys($amounts))
                ->get()
                ->keyBy('id');

            $items = collect($amounts)->map(function (int $amount, int|string $productId) use ($products, $notes) {
                $productId = (int) $productId;
                $item = new OrderItem([
                    'product_id' => $productId,
                    'amount' => $amount,
                    'notes' => filled($notes[(string) $productId] ?? null)
                        ? trim((string) $notes[(string) $productId])
                        : (filled($notes[$productId] ?? null) ? trim((string) $notes[$productId]) : null),
                ]);
                $item->setRelation('product', $products->get($productId));

                return $item;
            })->values();

            $order->setRelation('orderItems', $items);
        }

        if (array_key_exists('shipping_cost', $data)) {
            $order->shipping_cost = $data['shipping_cost'];
        }

        if (array_key_exists('tracking_number', $data)) {
            $order->tracking_number = $data['tracking_number'];
        }

        $warehouseComment = $this->data['warehouse_comment'] ?? $data['warehouse_comment'] ?? null;
        $order->warehouse_comment = filled($warehouseComment) ? trim((string) $warehouseComment) : null;

        if (isset($data['status'])) {
            $order->status = $data['status'] instanceof OrderStatus
                ? $data['status']
                : OrderStatus::tryFrom((string) $data['status']) ?? $order->status;
        }

        if (isset($data['user_id']) && (int) $data['user_id'] !== (int) $order->user_id) {
            $order->user_id = (int) $data['user_id'];
            $order->setRelation('user', User::query()->find($data['user_id']));
        }

        return $order;
    }

    public function summaryRollCount(): int
    {
        $amounts = OrderResource::normalizeAmounts(
            is_array($this->data['order_amounts'] ?? null)
                ? $this->data['order_amounts']
                : [],
        );

        return (int) array_sum($amounts);
    }

    public function updateSummaryLineAmount(int $productId, mixed $amount = null): void
    {
        $this->updateOrderCartAmount($productId, $amount);
    }

    public function removeSummaryLine(int $productId): void
    {
        $this->updateOrderCartAmount($productId, 0);

        $notes = is_array($this->data['order_notes'] ?? null) ? $this->data['order_notes'] : [];
        unset($notes[(string) $productId], $notes[$productId]);
        $this->data['order_notes'] = $notes;
    }

    public function updateSummaryLineNote(int $productId, mixed $notes = null): void
    {
        $this->onOrderNoteInputUpdated($productId, trim((string) ($notes ?? '')));
    }

    public function addSummaryProduct(int $productId): void
    {
        if ($productId <= 0 || ! Product::query()->whereKey($productId)->exists()) {
            return;
        }

        $amounts = is_array($this->data['order_amounts'] ?? null) ? $this->data['order_amounts'] : [];
        $current = (int) ($amounts[(string) $productId] ?? $amounts[$productId] ?? 0);
        $this->updateOrderCartAmount($productId, $current > 0 ? $current + 1 : 1);

        Notification::make()
            ->title($current > 0 ? 'Quantity increased' : 'Product added')
            ->success()
            ->send();
    }

    /**
     * @return array<int, string>
     */
    public function summaryProductOptions(string $search): array
    {
        $search = trim($search);
        if (Str::length($search) < 2) {
            return [];
        }

        $like = '%'.$search.'%';

        return Product::query()
            ->with(['color.collection', 'productType'])
            ->where(function ($query) use ($like): void {
                $query->where('product_code', 'like', $like)
                    ->orWhere('alternative_code', 'like', $like)
                    ->orWhere('dsv_code', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhereHas('color', function ($colorQuery) use ($like): void {
                        $colorQuery->where('color_name', 'like', $like)
                            ->orWhere('color_code', 'like', $like)
                            ->orWhereHas('collection', fn ($collectionQuery) => $collectionQuery->where('name', 'like', $like));
                    });
            })
            ->orderBy('product_code')
            ->limit(30)
            ->get()
            ->mapWithKeys(fn (Product $product): array => [
                (int) $product->id => $this->formatSummaryProductOption($product),
            ])
            ->all();
    }

    public function summaryProductLabel(mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $product = Product::query()
            ->with(['color.collection', 'productType'])
            ->find((int) $value);

        return $product instanceof Product ? $this->formatSummaryProductOption($product) : null;
    }

    protected function formatSummaryProductOption(Product $product): string
    {
        $code = trim((string) ($product->alternative_code ?: $product->product_code ?: $product->id));
        if ($product->isCatalog()) {
            $productType = $product->productType;
            $typeName = $productType instanceof ProductType
                ? (string) $productType->name
                : 'Catalog';

            return trim($code.' · '.$typeName.' · '.($product->name ?? ''));
        }

        $colorModel = $product->color instanceof Color ? $product->color : null;
        $collectionModel = $colorModel?->collection instanceof Collection
            ? $colorModel->collection
            : null;
        $collection = $collectionModel !== null ? (string) $collectionModel->name : '';
        $color = trim(implode(' ', array_filter([
            $colorModel !== null ? (string) $colorModel->color_code : null,
            $colorModel !== null ? (string) $colorModel->color_name : null,
        ])));

        return trim(implode(' · ', array_filter([$code, $collection, $color, $product->name ? $product->name.' m' : null])));
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label(__('filament-panels::resources/pages/edit-record.form.actions.save.label'))
                ->action(function (): void {
                    $this->form->validate();

                    if ($this->isTransitioningToApproved()) {
                        $this->replaceMountedAction('confirmOrderApproval');

                        return;
                    }

                    $this->save();
                })
                ->keyBindings(['mod+s']),
            $this->getCancelFormAction(),
        ];
    }

    protected function makeHeaderSaveAction(): Action
    {
        return Action::make('save')
            ->label(__('filament-panels::resources/pages/edit-record.form.actions.save.label'))
            ->action(function (): void {
                $this->form->validate();

                if ($this->isTransitioningToApproved()) {
                    $this->replaceMountedAction('confirmOrderApproval');

                    return;
                }

                $this->save();
            })
            ->keyBindings(['mod+s']);
    }

    /**
     * @param  list<string>|null  $toEmails
     * @param  list<string>|null  $ccEmails
     */
    public function resendEmail(
        ?string $emailBody = null,
        ?array $toEmails = null,
        ?array $ccEmails = null,
        ?string $subject = null,
    ): void {
        try {
            $orderForMail = $this->record->fresh(['orderItems.product.color.collection', 'user', 'package']);
            if (! $orderForMail instanceof Order) {
                throw new \RuntimeException('Order could not be reloaded for email.');
            }

            FulfillmentOrderMailer::send(
                $orderForMail,
                $emailBody,
                OrderResource::normalizeAmounts(
                    is_array($this->data['order_amounts'] ?? null)
                        ? $this->data['order_amounts']
                        : [],
                ),
                $toEmails,
                $ccEmails,
                $subject,
            );

            $this->record->refresh();

            Notification::make()
                ->title('Email sent to fulfillment warehouse')
                ->success()
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Email was not sent')
                ->body($exception->getMessage())
                ->warning()
                ->send();
        }
    }

    protected function warehouseEmailResultHtml(): HtmlString
    {
        $result = $this->warehouseEmailResult;
        if ($result === null) {
            return new HtmlString('');
        }

        $ok = (bool) ($result['ok'] ?? false);
        $title = e((string) ($result['title'] ?? ($ok ? 'Email sent' : 'Email was not sent')));
        $body = e((string) ($result['body'] ?? ''));
        $border = $ok ? '#16a34a' : '#dc2626';
        $bg = $ok ? '#f0fdf4' : '#fef2f2';
        $color = $ok ? '#14532d' : '#7f1d1d';

        return new HtmlString(
            '<div style="border:1px solid '.$border.';background:'.$bg.';color:'.$color.';padding:12px 14px;border-radius:6px;">'
            .'<div style="font-weight:600;letter-spacing:0.06em;text-transform:uppercase;font-size:12px;margin-bottom:4px;">'.$title.'</div>'
            .'<div style="font-size:13px;line-height:1.45;">'.$body.'</div>'
            .'</div>'
        );
    }

    /**
     * LT / EN PDF links for the first linked sales invoice (SharePoint web URLs).
     *
     * @return list<Action>
     */
    protected function invoiceLanguageHeaderActions(): array
    {
        /** @var Order $order */
        $order = $this->record;
        $invoice = $order->invoiceCollection()->first(
            fn (Invoice $row): bool => $row->canOpenLanguagePdf(),
        );

        if (! $invoice instanceof Invoice) {
            return [];
        }

        $pdfUrl = $invoice->primarySharepointUrl();
        if (! filled($pdfUrl)) {
            return [];
        }

        return [
            Action::make('openInvoicePdf')
                ->label('Invoice PDF')
                ->icon('heroicon-o-document-text')
                ->color('primary')
                ->url((string) $pdfUrl)
                ->openUrlInNewTab()
                ->tooltip('Open on SharePoint · '.$invoice->displayNumber()),
        ];
    }

    protected function resolveFormCustomer(): ?User
    {
        /** @var Order $order */
        $order = $this->record;
        $data = $this->form->getRawState();
        $userId = $data['user_id'] ?? $order->user_id;

        if (filled($userId)) {
            $found = User::query()->find($userId);

            return $found instanceof User ? $found : null;
        }

        return $order->user instanceof User ? $order->user : null;
    }

    protected function buildEmailPreviewFromForm(): string
    {
        /** @var Order $order */
        $order = $this->record;

        $data = $this->form->getRawState();
        $amounts = OrderResource::normalizeAmounts(
            is_array($this->data['order_amounts'] ?? null)
                ? $this->data['order_amounts']
                : (is_array($data['order_amounts'] ?? null) ? $data['order_amounts'] : []),
        );
        $packageId = filled($data['package_id'] ?? null)
            ? (int) $data['package_id']
            : (filled($order->package_id) ? (int) $order->package_id : null);
        $palletOverride = filled($data['pallet_count'] ?? null)
            ? (int) $data['pallet_count']
            : (filled($order->pallet_count) ? (int) $order->pallet_count : null);
        $palletCount = OrderPackageCalculator::resolvePalletCountFromAmounts($amounts, $packageId, $palletOverride);
        $warehouseComment = filled($data['warehouse_comment'] ?? null)
            ? trim((string) $data['warehouse_comment'])
            : (filled($order->warehouse_comment) ? trim((string) $order->warehouse_comment) : null);
        $notes = FulfillmentOrderMailer::normalizeNotes(
            is_array($this->data['order_notes'] ?? null)
                ? $this->data['order_notes']
                : (is_array($data['order_notes'] ?? null) ? $data['order_notes'] : []),
        );

        $body = FulfillmentOrderMailer::buildBody(
            (int) $order->getKey(),
            $amounts,
            $this->resolveFormCustomer(),
            $palletCount > 0 ? $palletCount : null,
            $warehouseComment,
            $notes,
        );

        $previewOrder = $order->replicate();
        $previewOrder->customer_courier = (bool) ($data['customer_courier'] ?? $order->customer_courier);
        if (array_key_exists('attachment', $data)) {
            $attachmentPath = Order::normalizeAttachmentPath($data['attachment']);
            if ($attachmentPath === null && is_array($data['attachment']) && $data['attachment'] !== []) {
                $attachmentPath = 'pending-upload';
            }
            $previewOrder->attachment = $attachmentPath;
        }

        return FulfillmentOrderMailer::withCustomerCourierNote($body, $previewOrder);
    }

    protected function isTransitioningToApproved(): bool
    {
        $data = $this->form->getRawState();
        $newStatus = $data['status'] ?? $this->record->status;

        return OrderResource::isTransitionToApproved($newStatus, $this->record->status);
    }

    protected function afterSave(): void
    {
        $amounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : ($this->form->getRawState()['order_amounts'] ?? []);
        $notes = is_array($this->data['order_notes'] ?? null)
            ? $this->data['order_notes']
            : ($this->form->getRawState()['order_notes'] ?? []);
        OrderResource::syncOrderItemsFromAmounts(
            $this->record,
            is_array($amounts) ? $amounts : [],
            is_array($notes) ? $notes : [],
        );
        $freshOrder = $this->record->fresh();
        if (! $freshOrder instanceof Order) {
            throw new \RuntimeException('Order could not be reloaded after save.');
        }

        OrderResource::recalculateOrderAmount($freshOrder);

        $freshOrder->loadCount('orderItems');
        ActivityLogger::log(
            ActivityLogEvent::OrderLineItemsSynced,
            'Order #'.$freshOrder->id.' line items updated ('.$freshOrder->order_items_count.' lines)',
            $freshOrder,
        );

        try {
            $syncedInvoices = OrderInvoiceCreator::syncExistingForOrder($freshOrder->load('invoices'));
            if ($syncedInvoices !== []) {
                Notification::make()
                    ->title('Invoice PDF regenerated on SharePoint')
                    ->body(count($syncedInvoices) === 1
                        ? 'Linked sales invoice was updated.'
                        : count($syncedInvoices).' linked sales invoices were updated.')
                    ->success()
                    ->send();
            }
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Order saved, but invoice PDF was not regenerated')
                ->body($exception->getMessage())
                ->warning()
                ->send();
        }

        if (! $this->sendEmailAfterSave) {
            $this->pendingEmailBody = null;
            $this->pendingEmailSubject = null;

            return;
        }

        try {
            FulfillmentOrderMailer::send(
                $freshOrder->load(['orderItems.product.color.collection', 'user']),
                $this->pendingEmailBody,
                OrderResource::normalizeAmounts(is_array($amounts) ? $amounts : []),
                null,
                null,
                $this->pendingEmailSubject,
            );

            $this->record->refresh();

            Notification::make()
                ->title('Email sent to fulfillment warehouse')
                ->success()
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Order saved, but email was not sent')
                ->body($exception->getMessage())
                ->warning()
                ->send();
        } finally {
            $this->sendEmailAfterSave = false;
            $this->pendingEmailBody = null;
            $this->pendingEmailSubject = null;
        }
    }
}
