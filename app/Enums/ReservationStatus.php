<?php

namespace App\Enums;

enum ReservationStatus: string
{
    case Reserved = 'reserved';
    case Ready = 'ready';
    case Converted = 'converted';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Reserved => 'Reserved',
            self::Ready => 'Ready',
            self::Converted => 'Pending order',
            self::Cancelled => 'Cancelled',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Reserved => 'warning',
            self::Ready => 'success',
            self::Converted => 'info',
            self::Cancelled => 'danger',
        };
    }

    public function holdsUpcoming(): bool
    {
        return $this === self::Reserved;
    }

    public function holdsStock(): bool
    {
        return $this === self::Ready;
    }

    public function isOpen(): bool
    {
        return $this === self::Reserved || $this === self::Ready;
    }

    public static function fromMixed(mixed $status): ?self
    {
        if ($status instanceof self) {
            return $status;
        }

        if ($status === null || $status === '') {
            return null;
        }

        return self::tryFrom((string) $status);
    }
}
