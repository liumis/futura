<?php

namespace App\Filament\Customer\Resources\Orders\Pages;

use App\Enums\ActivityLogEvent;
use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\Concerns\HandlesOrderQuickOrder;
use App\Filament\Admin\Resources\Orders\OrderResource as AdminOrderResource;
use App\Filament\Customer\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\OrderNotifier;
use App\Services\OrderStockAllocator;
use App\Services\ReservationService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Schema as SchemaFacade;

class CreateOrder extends CreateRecord
{
    use HandlesOrderQuickOrder;

    protected static string $resource = OrderResource::class;

    protected static bool $canCreateAnother = false;

    /**
     * @var array<string|int, mixed>|null
     */
    protected ?array $pendingOrderAmounts = null;

    protected bool $saveAsDraft = false;

    protected bool $makeReservation = false;

    protected ?int $createdReservationId = null;

    protected bool $createdOrderKept = true;

    protected bool $createdDraftFromReservation = false;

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
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $this->orderPageContent($schema);
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('create')
                ->label('Submit order')
                ->modalHeading('Submit order')
                ->modalDescription('Review the package summary, add a comment if needed, then confirm.')
                ->modalSubmitActionLabel('Confirm')
                ->schema(fn (): array => $this->customerSubmitOrderModalSchema())
                ->fillForm(fn (): array => $this->customerSubmitCommentFill())
                ->action(function (array $data): void {
                    $this->applyCustomerSubmitComment($data);
                    $this->saveAsDraft = false;
                    $this->create();
                }),
            Action::make('makeReservation')
                ->label('Reserve')
                ->color('gray')
                ->modalHeading('Reserve')
                ->modalDescription('Review the upcoming items, add a comment if needed, then confirm.')
                ->modalSubmitActionLabel('Confirm')
                ->schema(fn (): array => $this->customerMakeReservationModalSchema())
                ->fillForm(fn (): array => $this->customerSubmitCommentFill())
                ->disabled(fn (): bool => ! $this->cartHasReservableUpcoming())
                ->action(function (array $data): void {
                    $this->applyCustomerSubmitComment($data);
                    $this->makeReservation = true;
                    $this->saveAsDraft = true;
                    $this->create();
                }),
            Action::make('saveAsDraft')
                ->label('Save as draft')
                ->color('gray')
                ->action(function (): void {
                    $this->saveAsDraft = true;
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
        $data['status'] = $this->saveAsDraft
            ? OrderStatus::Draft->value
            : OrderStatus::Pending->value;
        $data['user_id'] = auth()->id();
        $data['shipping_cost'] = $data['shipping_cost'] ?? 0;

        if (SchemaFacade::hasColumn('orders', 'order_date')) {
            $data['order_date'] = now();
        }

        if (SchemaFacade::hasColumn('orders', 'name')) {
            $data['name'] = '';
        }

        if (! SchemaFacade::hasColumn('orders', 'shipping_cost')) {
            unset($data['shipping_cost']);
        }

        unset($data['tracking_number'], $data['customer_courier'], $data['attachment'], $data['attachment_name']);
        $data['pallet_count'] = null;
        $data['customer_courier'] = false;

        $data['package_id'] = AdminOrderResource::packageIdFromAmounts(
            is_array($this->pendingOrderAmounts) ? $this->pendingOrderAmounts : [],
        );

        $comment = $data['warehouse_comment'] ?? $this->data['warehouse_comment'] ?? null;
        $data['warehouse_comment'] = filled($comment) ? trim((string) $comment) : null;

        return $data;
    }

    protected function afterCreate(): void
    {
        $amounts = is_array($this->pendingOrderAmounts) ? $this->pendingOrderAmounts : [];

        if ($this->makeReservation) {
            $this->finishCustomerReservation($amounts);
            $this->makeReservation = false;
            $this->saveAsDraft = false;
            $this->clearOrderCreateDraft(notify: false);

            return;
        }

        if ($this->saveAsDraft) {
            AdminOrderResource::syncOrderItemsFromAmounts($this->record, $amounts);
            OrderStockAllocator::applyCreated($this->record->fresh(['orderItems']));
            AdminOrderResource::recalculateOrderAmount($this->record->fresh());

            $order = $this->record->fresh();
            $order->loadCount('orderItems');
            ActivityLogger::log(
                ActivityLogEvent::OrderLineItemsSynced,
                'Order #'.$order->id.' line items set ('.$order->order_items_count.' lines)',
                $order,
            );

            $this->saveAsDraft = false;
            $this->clearOrderCreateDraft(notify: false);

            return;
        }

        $order = $this->record;
        if (! $order instanceof Order) {
            return;
        }

        $result = app(ReservationService::class)->finalizeCustomerSubmission($order, $amounts);
        $this->createdReservationId = $result['reservation']?->id;
        $this->createdOrderKept = $result['order'] !== null;

        if ($result['order'] !== null) {
            $order = $result['order'];
            $order->loadCount('orderItems');
            ActivityLogger::log(
                ActivityLogEvent::OrderLineItemsSynced,
                'Order #'.$order->id.' line items set ('.$order->order_items_count.' lines)',
                $order,
            );
            OrderNotifier::created($order);
        }

        $this->saveAsDraft = false;
        $this->clearOrderCreateDraft(notify: false);
    }

    /**
     * @param  array<string|int, mixed>  $amounts
     */
    protected function finishCustomerReservation(array $amounts): void
    {
        $order = $this->record;
        if (! $order instanceof Order) {
            return;
        }

        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        $split = app(ReservationService::class)->splitAmounts($amounts, $order);
        if ($split['reservation'] === []) {
            AdminOrderResource::syncOrderItemsFromAmounts($order, $amounts);
            AdminOrderResource::recalculateOrderAmount($order->fresh());
            $this->createdOrderKept = true;
            $this->createdDraftFromReservation = true;

            Notification::make()
                ->title('Nothing to reserve')
                ->body('Add upcoming items to the cart, then make a reservation.')
                ->warning()
                ->send();

            return;
        }

        $comment = $order->warehouse_comment;
        $reservation = app(ReservationService::class)->createForUser(
            $user,
            $split['reservation'],
            is_string($comment) ? $comment : null,
        );
        $this->createdReservationId = $reservation->id;

        if ($split['order'] !== []) {
            AdminOrderResource::syncOrderItemsFromAmounts($order, $split['order']);
            AdminOrderResource::recalculateOrderAmount($order->fresh());
            $this->createdOrderKept = true;
            $this->createdDraftFromReservation = true;

            return;
        }

        $order->delete();
        $this->createdOrderKept = false;
    }

    protected function getRedirectUrl(): string
    {
        if ($this->createdReservationId !== null) {
            return \App\Filament\Customer\Resources\Reservations\ReservationResource::getUrl('index');
        }

        return $this->getResource()::getUrl('index');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->createdReservationId !== null && $this->createdDraftFromReservation) {
            return 'Reservation created. In-stock items were saved as a draft.';
        }

        if ($this->createdReservationId !== null && ! $this->createdOrderKept) {
            return 'Reservation created. We will email you when the products are in stock.';
        }

        if ($this->record?->status === OrderStatus::Draft) {
            return 'Order saved as draft';
        }

        if (! $this->createdOrderKept && $this->createdReservationId !== null) {
            return 'Reservation created. We will email you when the products are in stock.';
        }

        if ($this->createdReservationId !== null) {
            return 'Order submitted. Upcoming items were saved as a reservation.';
        }

        return 'Order submitted. You can edit it for 2 hours.';
    }
}
