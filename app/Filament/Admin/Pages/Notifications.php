<?php

namespace App\Filament\Admin\Pages;

use App\Enums\AdminModule;
use App\Filament\Admin\Concerns\SendsStaffDirectMessages;
use App\Services\LowStockNotifier;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

class Notifications extends Page
{
    use SendsStaffDirectMessages;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-bell';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Notifications';

    protected static ?string $slug = 'notifications';

    protected string $view = 'filament.admin.pages.notifications';

    /**
     * @var list<string>
     */
    public array $selected = [];

    public bool $selectAll = false;

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public static function getUnreadCount(): int
    {
        return (int) (auth()->user()?->unreadNotifications()->count() ?? 0);
    }

    /**
     * @return Collection<int, DatabaseNotification>
     */
    public function getNotifications(): Collection
    {
        $user = auth()->user();

        if ($user === null) {
            return collect();
        }

        return $user->notifications()->latest()->get();
    }

    /**
     * @return list<string>
     */
    protected function notificationIds(): array
    {
        return $this->getNotifications()
            ->map(fn (DatabaseNotification $notification): string => (string) $notification->getKey())
            ->values()
            ->all();
    }

    public function updatedSelectAll(bool $value): void
    {
        $this->selected = $value ? $this->notificationIds() : [];
    }

    public function updatedSelected(): void
    {
        $ids = $this->notificationIds();
        $this->selectAll = $ids !== [] && count($this->selected) === count($ids)
            && collect($this->selected)->diff($ids)->isEmpty();
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->sendDirectMessageAction(),

            Action::make('checkLowStock')
                ->label('Check low stock now')
                ->icon('heroicon-o-exclamation-triangle')
                ->color('warning')
                ->visible(fn (): bool => auth()->user()?->canAccessModule(AdminModule::WarehouseShipping) ?? false)
                ->action(function (): void {
                    $notified = LowStockNotifier::run();

                    Notification::make()
                        ->title($notified > 0
                            ? 'Low stock notifications sent to '.$notified.' user(s)'
                            : 'No new low stock notifications')
                        ->body($notified > 0
                            ? null
                            : 'Either stock is above the limit, no users opted in, or recipients already have an unread alert.')
                        ->success()
                        ->send();
                }),

            Action::make('hideSelected')
                ->label(fn (): string => $this->selected === []
                    ? 'Hide selected'
                    : 'Hide selected ('.count($this->selected).')')
                ->icon('heroicon-o-eye-slash')
                ->color('gray')
                ->disabled(fn (): bool => $this->selected === [])
                ->requiresConfirmation()
                ->modalHeading('Hide selected notifications?')
                ->modalDescription('They will be removed from your list.')
                ->modalSubmitActionLabel('Hide')
                ->action(fn () => $this->hideSelectedNotifications()),

            Action::make('markAllAsRead')
                ->label('Mark all as read')
                ->color('gray')
                ->visible(fn (): bool => static::getUnreadCount() > 0)
                ->action(function (): void {
                    auth()->user()?->unreadNotifications->markAsRead();
                }),
        ];
    }

    public function hideSelectedNotifications(): void
    {
        $user = auth()->user();
        $ids = array_values(array_filter($this->selected, fn (mixed $id): bool => filled($id)));

        if ($user === null || $ids === []) {
            return;
        }

        $deleted = $user->notifications()->whereIn('id', $ids)->delete();

        $this->selected = [];
        $this->selectAll = false;

        Notification::make()
            ->title($deleted === 1
                ? '1 notification hidden'
                : $deleted.' notifications hidden')
            ->success()
            ->send();
    }

    public function deleteNotification(string $notificationId): void
    {
        $user = auth()->user();

        if ($user === null || blank($notificationId)) {
            return;
        }

        $notification = $user->notifications()->whereKey($notificationId)->first();

        if ($notification === null) {
            return;
        }

        $notification->delete();
        $this->selected = array_values(array_filter(
            $this->selected,
            fn (string $id): bool => $id !== (string) $notificationId,
        ));
        $this->updatedSelected();

        Notification::make()
            ->title('Notification hidden')
            ->success()
            ->send();
    }
}
