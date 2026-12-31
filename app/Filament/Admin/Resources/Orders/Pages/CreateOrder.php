<?php

namespace App\Filament\Admin\Resources\Orders\Pages;

use App\Enums\ActivityLogEvent;
use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\Concerns\HandlesOrderQuickOrder;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\FulfillmentOrderMailer;
use App\Services\OrderNotifier;
use App\Services\OrderPackageCalculator;
use App\Services\OrderStockAllocator;
use App\Services\ReservationService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Schema as SchemaFacade;

class CreateOrder extends CreateRecord
{
    use HandlesOrderQuickOrder;

    protected static string $resource = OrderResource::class;

    /**
     * @var array<string|int, mixed>|null
     */
    protected ?array $pendingOrderAmounts = null;

    protected bool $sendEmailAfterCreate = false;

    protected bool $saveAsDraft = false;

    protected bool $makeReservation = false;

    protected ?int $createdReservationId = null;

    protected ?string $pendingEmailBody = null;

    protected ?string $pendingEmailSubject = null;

    public function mount(): void
    {
        parent::mount();

        if ($this->restoreOrderCreateDraft()) {
            Notification::make()
                ->title('Unfinished order draft restored')
                ->body('Cart, quick-order paste, and comments were loaded from your last session. Use Clear draft to discard.')
                ->info()
                ->send();
        }
    }

    public function updated(string $name, mixed $value): void
    {
        if (str_starts_with($name, 'data.')) {
            $this->persistOrderCreateDraft();
        }
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->quickOrderAction(),
            $this->clearOrderCreateDraftAction(),
            $this->expandOrderCartAction(),
            $this->reserveFromCartAction(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $this->orderPageContent($schema);
    }

    public function confirmOrderApprovalAction(): Action
    {
        return Action::make('confirmOrderApproval')
            ->modalHeading('Mark as Ordered')
            ->modalDescription('Review the fulfillment email and choose how to send the order to the warehouse.')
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
                'email_subject' => FulfillmentOrderMailer::defaultSubject(0, $this->resolveFormCustomer()),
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
                $this->sendEmailAfterCreate = (bool) ($arguments['sendEmail'] ?? false);
                $this->create();
            });
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('create')
                ->label(__('filament-panels::resources/pages/create-record.form.actions.create.label'))
                ->action(function (): void {
                    $this->saveAsDraft = false;
                    $this->form->validate();

                    if ($this->isOrderedStatus()) {
                        $this->replaceMountedAction('confirmOrderApproval');

                        return;
                    }

                    $this->sendEmailAfterCreate = false;
                    $this->pendingEmailBody = null;
                    $this->pendingEmailSubject = null;
                    $this->create();
                })
                ->extraAttributes(['wire:target' => "mountAction('create')"])
                ->keyBindings(['mod+s']),
            Action::make('makeReservation')
                ->label('Reserve')
                ->color('gray')
                ->modalHeading('Reserve')
                ->modalDescription(fn (): \Illuminate\Support\HtmlString => $this->reservationHoldModalDescription())
                ->modalSubmitActionLabel('Confirm')
                ->schema(fn (): array => $this->customerMakeReservationModalSchema())
                ->fillForm(fn (): array => $this->customerSubmitCommentFill())
                ->disabled(fn (): bool => ! $this->cartHasReservableItems())
                ->extraAttributes([
                    'data-order-page-reserve' => 'true',
                    'wire:target' => "mountAction('makeReservation')",
                ])
                ->action(function (array $data): void {
                    $this->applyCustomerSubmitComment($data);
                    $this->makeReservation = true;
                    $this->saveAsDraft = true;
                    $this->sendEmailAfterCreate = false;
                    $this->pendingEmailBody = null;
                    $this->pendingEmailSubject = null;
                    $this->create();
                }),
            Action::make('saveAsDraft')
                ->label('Save as draft')
                ->color('gray')
                ->extraAttributes(['wire:target' => "mountAction('saveAsDraft')"])
                ->action(function (): void {
                    $this->saveAsDraft = true;
                    $this->makeReservation = false;
                    $this->sendEmailAfterCreate = false;
                    $this->pendingEmailBody = null;
                    $this->pendingEmailSubject = null;
                    $this->create();
                }),
            $this->getCancelFormAction(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingOrderAmounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : ($data['order_amounts'] ?? []);
        unset($data['order_amounts']);
        $data['amount'] = '0.00';

        if (! filled($data['pallet_count'] ?? null)) {
            $data['pallet_count'] = null;
        } else {
            $data['pallet_count'] = max(1, (int) $data['pallet_count']);
        }

        if ($this->saveAsDraft) {
            $data['status'] = OrderStatus::Draft->value;
        } elseif (auth()->user()?->hasRole('customer')) {
            $data['status'] = OrderStatus::Pending->value;
            $data['user_id'] = auth()->id();
        }

        if (SchemaFacade::hasColumn('orders', 'order_date')) {
            $data['order_date'] = now();
        }

        if (SchemaFacade::hasColumn('orders', 'name')) {
            $data['name'] = '';
        }

        if (! SchemaFacade::hasColumn('orders', 'shipping_cost')) {
            unset($data['shipping_cost']);
        }

        return OrderResource::normalizeCustomerCourierData($data);
    }

    protected function afterCreate(): void
    {
        if ($this->makeReservation) {
            $this->finishStaffReservation(
                is_array($this->pendingOrderAmounts) ? $this->pendingOrderAmounts : [],
            );
            $this->makeReservation = false;
            $this->saveAsDraft = false;
            $this->clearOrderCreateDraft(notify: false);

            return;
        }

        OrderResource::syncOrderItemsFromAmounts(
            $this->record,
            is_array($this->pendingOrderAmounts) ? $this->pendingOrderAmounts : [],
        );
        OrderStockAllocator::applyCreated($this->record->fresh(['orderItems']));
        OrderResource::recalculateOrderAmount($this->record->fresh());

        $order = $this->record->fresh();
        $order->loadCount('orderItems');
        ActivityLogger::log(
            ActivityLogEvent::OrderLineItemsSynced,
            'Order #'.$order->id.' line items set ('.$order->order_items_count.' lines)',
            $order,
        );

        OrderNotifier::created($order);

        $this->saveAsDraft = false;
        $this->clearOrderCreateDraft(notify: false);

        if (! $this->sendEmailAfterCreate) {
            $this->pendingEmailBody = null;
            $this->pendingEmailSubject = null;

            return;
        }

        try {
            FulfillmentOrderMailer::send(
                $order->load(['orderItems.product.color.collection', 'user']),
                $this->pendingEmailBody,
                OrderResource::normalizeAmounts(
                    is_array($this->pendingOrderAmounts) ? $this->pendingOrderAmounts : [],
                ),
                null,
                null,
                $this->pendingEmailSubject,
            );

            Notification::make()
                ->title('Email sent to fulfillment warehouse')
                ->success()
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Order created, but email was not sent')
                ->body($exception->getMessage())
                ->warning()
                ->send();
        } finally {
            $this->sendEmailAfterCreate = false;
            $this->pendingEmailBody = null;
            $this->pendingEmailSubject = null;
        }
    }

    protected function resolveFormCustomer(): ?User
    {
        $data = $this->form->getRawState();
        $userId = $data['user_id'] ?? null;

        if (! filled($userId)) {
            return null;
        }

        $found = User::query()->find($userId);

        return $found instanceof User ? $found : null;
    }

    protected function buildEmailPreviewFromForm(): string
    {
        $data = $this->form->getRawState();
        $amounts = OrderResource::normalizeAmounts(
            is_array($this->data['order_amounts'] ?? null)
                ? $this->data['order_amounts']
                : (is_array($data['order_amounts'] ?? null) ? $data['order_amounts'] : []),
        );
        $packageId = filled($data['package_id'] ?? null) ? (int) $data['package_id'] : null;
        $palletOverride = filled($data['pallet_count'] ?? null) ? (int) $data['pallet_count'] : null;
        $palletCount = OrderPackageCalculator::resolvePalletCountFromAmounts($amounts, $packageId, $palletOverride);
        $warehouseComment = filled($data['warehouse_comment'] ?? null)
            ? trim((string) $data['warehouse_comment'])
            : null;

        $body = FulfillmentOrderMailer::buildBody(
            0,
            $amounts,
            $this->resolveFormCustomer(),
            $palletCount > 0 ? $palletCount : null,
            $warehouseComment,
        );

        $attachment = $data['attachment'] ?? null;
        $attachmentPath = Order::normalizeAttachmentPath($attachment);
        if ($attachmentPath === null && is_array($attachment) && $attachment !== []) {
            $attachmentPath = 'pending-upload';
        }

        $previewOrder = new Order([
            'customer_courier' => (bool) ($data['customer_courier'] ?? false),
            'attachment' => $attachmentPath,
            'attachment_name' => is_string($data['attachment_name'] ?? null) ? $data['attachment_name'] : null,
        ]);

        return FulfillmentOrderMailer::withCustomerCourierNote($body, $previewOrder);
    }

    protected function isOrderedStatus(): bool
    {
        $status = $this->form->getRawState()['status'] ?? OrderStatus::Placed->value;

        return OrderResource::isOrderedStatus($status);
    }

    /**
     * @param  array<string|int, mixed>  $amounts
     */
    protected function finishStaffReservation(array $amounts): void
    {
        $order = $this->record;
        if (! $order instanceof Order) {
            return;
        }

        $customer = $order->user;
        if (! $customer instanceof User) {
            $customer = $this->resolveFormCustomer();
        }

        if (! $customer instanceof User) {
            Notification::make()
                ->title('Select a customer')
                ->body('Choose a customer, then reserve.')
                ->warning()
                ->send();

            return;
        }

        $reservable = app(ReservationService::class)->reservableAmounts($amounts, $order);
        if ($reservable === []) {
            OrderResource::syncOrderItemsFromAmounts($order, $amounts);
            OrderResource::recalculateOrderAmount($order->fresh());

            Notification::make()
                ->title('Nothing to reserve')
                ->body('Add items to the cart, then reserve.')
                ->warning()
                ->send();

            return;
        }

        $comment = $order->warehouse_comment;
        $reservation = app(ReservationService::class)->createForUser(
            $customer,
            $reservable,
            is_string($comment) ? $comment : null,
        );
        $this->createdReservationId = $reservation->id;
        $order->delete();
    }

    protected function getRedirectUrl(): string
    {
        if ($this->createdReservationId !== null) {
            return \App\Filament\Admin\Resources\Reservations\ReservationResource::getUrl('index');
        }

        return parent::getRedirectUrl();
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->createdReservationId !== null) {
            return 'Reservation created. In-stock items are held for 7 calendar days.';
        }

        $record = $this->record;

        return $record instanceof Order && $record->status === OrderStatus::Draft
            ? 'Order saved as draft'
            : parent::getCreatedNotificationTitle();
    }
}
