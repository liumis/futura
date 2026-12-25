<?php

namespace App\Filament\Customer\Resources\Orders\Pages;

use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\Concerns\HandlesOrderQuickOrder;
use App\Filament\Admin\Resources\Orders\OrderResource as AdminOrderResource;
use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Filament\Customer\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Services\ReservationService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;

class EditOrder extends EditRecord
{
    use HandlesOrderQuickOrder;

    protected static string $resource = OrderResource::class;

    public function getSubheading(): ?string
    {
        $record = $this->getRecord();
        if (! $record instanceof Order) {
            return null;
        }

        if ($record->status === OrderStatus::Draft) {
            return 'This draft is saved for you. Submit it when the order is ready.';
        }

        if ($record->status !== OrderStatus::Pending) {
            return null;
        }

        $expiresAt = $record->pendingEditExpiresAt();
        if ($expiresAt === null) {
            return 'You can edit this pending order for 2 hours after submit.';
        }

        return 'You can edit this pending order until '.$expiresAt
            ->timezone((string) config('app.display_timezone', 'Europe/Vilnius'))
            ->format('Y-m-d H:i').'. After that it is confirmed automatically.';
    }

    /**
     * @var array<string|int, mixed>|null
     */
    protected ?array $pendingOrderAmounts = null;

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
        $this->record->loadMissing('orderItems');
        foreach ($this->record->orderItems as $item) {
            $amounts[(string) $item->product_id] = $item->amount;
        }
        $data['order_amounts'] = $amounts;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var Order $record */
        $record = $this->record;

        if (! $record->isCustomerEditable() || (int) $record->user_id !== (int) auth()->id()) {
            Notification::make()
                ->title('This order can no longer be edited')
                ->warning()
                ->send();

            throw new Halt;
        }

        $this->pendingOrderAmounts = is_array($this->data['order_amounts'] ?? null)
            ? $this->data['order_amounts']
            : ($data['order_amounts'] ?? []);
        unset(
            $data['order_amounts'],
            $data['status'],
            $data['tracking_number'],
            $data['pallet_count'],
            $data['customer_courier'],
            $data['attachment'],
            $data['attachment_name'],
        );
        $data['user_id'] = auth()->id();
        $data['package_id'] = AdminOrderResource::packageIdFromAmounts(
            is_array($this->pendingOrderAmounts) ? $this->pendingOrderAmounts : [],
        );

        if ($record->status === OrderStatus::Draft) {
            $comment = $this->data['warehouse_comment'] ?? $data['warehouse_comment'] ?? $record->warehouse_comment;
            $data['warehouse_comment'] = filled($comment) ? trim((string) $comment) : null;
        }

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->pendingOrderAmounts !== null) {
            $record = $this->getRecord();
            if ($record instanceof Order && $record->status === OrderStatus::Pending) {
                $result = app(ReservationService::class)->finalizeCustomerSubmission(
                    $record,
                    $this->pendingOrderAmounts,
                );

                if ($result['order'] === null && $result['reservation'] !== null) {
                    Notification::make()
                        ->title('Reservation created')
                        ->body('We will email you when the products are in stock.')
                        ->success()
                        ->send();

                    $this->redirect(\App\Filament\Customer\Resources\Reservations\ReservationResource::getUrl('index'));
                }
            } elseif ($record instanceof Order) {
                AdminOrderResource::syncOrderItemsFromAmounts(
                    $record,
                    $this->pendingOrderAmounts,
                );
                AdminOrderResource::recalculateOrderAmount($record->fresh());
            }
            $this->pendingOrderAmounts = null;
        }
    }

    /**
     * @return array<Action | ActionGroup>
     */
    protected function buildHeaderActions(): array
    {
        return [
            $this->quickOrderAction(),
            $this->expandOrderCartAction(),
            Action::make('submitOrder')
                ->label('Submit order')
                ->color('success')
                ->modalHeading('Submit order')
                ->modalDescription('Review the package summary, add a comment if needed, then confirm. You can still edit the order for 2 hours after submit.')
                ->modalSubmitActionLabel('Confirm')
                ->schema(fn (): array => $this->customerSubmitOrderModalSchema())
                ->fillForm(fn (): array => $this->customerSubmitCommentFill())
                ->visible(function (): bool {
                    $record = $this->getRecord();

                    return $record instanceof Order && $record->status === OrderStatus::Draft;
                })
                ->action(function (array $data): void {
                    $this->applyCustomerSubmitComment($data);
                    $this->submitDraftOrder();
                }),
            Action::make('makeReservation')
                ->label('Reserve')
                ->color('gray')
                ->modalHeading('Reserve')
                ->modalDescription('Review the upcoming items, add a comment if needed, then confirm.')
                ->modalSubmitActionLabel('Confirm')
                ->schema(fn (): array => $this->customerMakeReservationModalSchema())
                ->fillForm(fn (): array => $this->customerSubmitCommentFill())
                ->visible(function (): bool {
                    $record = $this->getRecord();

                    return $record instanceof Order && $record->status === OrderStatus::Draft;
                })
                ->disabled(fn (): bool => ! $this->cartHasReservableUpcoming())
                ->action(function (array $data): void {
                    $this->applyCustomerSubmitComment($data);
                    $this->makeReservationFromDraft();
                }),
            ...parent::buildHeaderActions(),
        ];
    }

    protected function makeReservationFromDraft(): void
    {
        $record = $this->record;
        if (! $record instanceof Order || $record->status !== OrderStatus::Draft || (int) $record->user_id !== (int) auth()->id()) {
            Notification::make()
                ->title('This order cannot be reserved')
                ->warning()
                ->send();

            return;
        }

        try {
            $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
        } catch (Halt) {
            return;
        }

        $record->refresh();
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        $amounts = $record->orderItems()->pluck('amount', 'product_id')->all();
        $split = app(ReservationService::class)->splitAmounts($amounts, $record);
        if ($split['reservation'] === []) {
            Notification::make()
                ->title('Nothing to reserve')
                ->body('Add upcoming items to the cart, then make a reservation.')
                ->warning()
                ->send();

            return;
        }

        app(ReservationService::class)->createForUser(
            $user,
            $split['reservation'],
            $record->warehouse_comment,
        );

        if ($split['order'] !== []) {
            AdminOrderResource::syncOrderItemsFromAmounts($record, $split['order']);
            AdminOrderResource::recalculateOrderAmount($record->fresh());

            Notification::make()
                ->title('Reservation created')
                ->body('In-stock items were kept on this draft.')
                ->success()
                ->send();

            $this->redirect($this->getResource()::getUrl('edit', ['record' => $record]));

            return;
        }

        $record->delete();

        Notification::make()
            ->title('Reservation created')
            ->body('We will email you when the products are in stock.')
            ->success()
            ->send();

        $this->redirect(\App\Filament\Customer\Resources\Reservations\ReservationResource::getUrl('index'));
    }

    protected function submitDraftOrder(): void
    {
        /** @var Order $record */
        $record = $this->record;

        if ($record->status !== OrderStatus::Draft || (int) $record->user_id !== (int) auth()->id()) {
            Notification::make()
                ->title('This order cannot be submitted')
                ->warning()
                ->send();

            return;
        }

        // Persist any unsaved line edits first when possible.
        if (method_exists($this, 'save')) {
            try {
                $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
            } catch (Halt) {
                return;
            }
        }

        $record->refresh();
        $result = app(ReservationService::class)->finalizeCustomerSubmission($record);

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
            ->title('Order submitted')
            ->body($result['reservation'] !== null
                ? 'In-stock items are pending. Upcoming items were saved as a reservation.'
                : 'Order #'.$record->id.' is pending. You can edit it for 2 hours.')
            ->success()
            ->send();

        $this->redirect($this->getResource()::getUrl('index'));
    }
}
