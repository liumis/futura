<?php

namespace App\Enums;

enum DocumentSignatureMark: string
{
    case Unsigned = 'unsigned';
    case Physical = 'physical';
    case Electronic = 'electronic';
    case Awaiting = 'awaiting';

    public function label(): string
    {
        return match ($this) {
            self::Unsigned => 'Unsigned',
            self::Physical => 'Physical signature',
            self::Electronic => 'Electronic signature',
            self::Awaiting => 'Awaiting e-signature',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Unsigned => 'gray',
            self::Physical => 'info',
            self::Electronic => 'success',
            self::Awaiting => 'warning',
        };
    }
}
