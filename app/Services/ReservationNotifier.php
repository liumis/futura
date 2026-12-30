<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Filament\Admin\Resources\Reservations\ReservationResource;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\NewReservationNotification;
use App\Support\Money;
use Illuminate\Support\Collection;

class ReservationNotifier
{
    /**
     * Notify opted-in staff that a customer reservation was created.
     *
     * @return int Number of users notified.
     */
    public static function created(Reservation $reservation): int
    {
        $reservation->loadMissing('user');

        $notification = new NewReservationNotification(
            reservationId: (int) $reservation->id,
            customerLabel: self::customerLabel($reservation),
            totalFormatted: Money::format($reservation->amount),
            statusLabel: $reservation->statusEnum()?->label() ?? '—',
            url: ReservationResource::getUrl('index', panel: 'admin'),
        );

        $notified = 0;

        foreach (self::recipients() as $user) {
            $user->notify($notification);
            $notified++;
        }

        return $notified;
    }

    private static function customerLabel(Reservation $reservation): string
    {
        $user = $reservation->user;

        if ($user === null) {
            return 'Unknown customer';
        }

        $company = trim((string) ($user->company_name ?? ''));
        if ($company !== '') {
            return $company;
        }

        $name = trim(implode(' ', array_filter([$user->name, $user->surname])));
        if ($name !== '') {
            return $name;
        }

        return (string) ($user->email ?? 'Unknown customer');
    }

    /**
     * Staff who want customer-reservation notifications (excluding the actor).
     *
     * @return Collection<int, User>
     */
    private static function recipients(): Collection
    {
        $actorId = auth()->id();

        return User::query()
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', User::ROLE_CUSTOMER))
            ->when($actorId !== null, fn ($query) => $query->whereKeyNot($actorId))
            ->with('roles')
            ->get()
            ->filter(fn (User $user): bool => $user->wantsNotification(NotificationType::CustomerReservations))
            ->values();
    }
}
