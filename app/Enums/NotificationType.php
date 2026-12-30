<?php

namespace App\Enums;

enum NotificationType: string
{
    case CustomerOrders = 'customer_orders';
    case CustomerReservations = 'customer_reservations';
    case LowStock = 'low_stock';
    case Personal = 'personal';
    case Direct = 'direct';
    case ContractExpiration = 'contract_expiration';
    case RegularPayment = 'regular_payment';

    public function label(): string
    {
        return match ($this) {
            self::CustomerOrders => 'Customer orders',
            self::CustomerReservations => 'Customer reservations',
            self::LowStock => 'Low stock',
            self::Personal => 'Personal',
            self::Direct => 'Direct messages',
            self::ContractExpiration => 'Fixed-term contract ending',
            self::RegularPayment => 'Regular payments',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $case): array => [$case->value => $case->label()])
            ->all();
    }
}
