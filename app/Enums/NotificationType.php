<?php

namespace App\Enums;

enum NotificationType: string
{
    case CustomerOrders = 'customer_orders';
    case LowStock = 'low_stock';
    case Personal = 'personal';
    case Direct = 'direct';
    case ContractExpiration = 'contract_expiration';

    public function label(): string
    {
        return match ($this) {
            self::CustomerOrders => 'Customer orders',
            self::LowStock => 'Low stock',
            self::Personal => 'Personal',
            self::Direct => 'Direct messages',
            self::ContractExpiration => 'Fixed-term contract ending',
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
