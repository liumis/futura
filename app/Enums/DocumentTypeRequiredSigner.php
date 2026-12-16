<?php

namespace App\Enums;

enum DocumentTypeRequiredSigner: string
{
    case Employee = 'employee';
    case Accountant = 'accountant';
    case Manager = 'manager';

    public function label(): string
    {
        return match ($this) {
            self::Employee => 'Document author (employee)',
            self::Accountant => 'Accountant',
            self::Manager => 'Manager',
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
