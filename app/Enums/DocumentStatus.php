<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case New = 'new';
    case Approved = 'approved';
    case ApprovedOutside = 'approved_outside';
    case Signed = 'signed';
    case PaperSigned = 'paper_signed';
    case NotNeeded = 'not_needed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Approved => 'Approved',
            self::ApprovedOutside => 'Approved outside system',
            self::Signed => 'Signed',
            self::PaperSigned => 'Paper signed',
            self::NotNeeded => 'No approval needed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::New => 'gray',
            self::Approved, self::Signed => 'success',
            self::ApprovedOutside, self::PaperSigned => 'info',
            self::NotNeeded => 'gray',
            self::Cancelled => 'danger',
        };
    }

    public function locksDocument(): bool
    {
        return $this === self::Approved || $this === self::ApprovedOutside;
    }

    public function asksForApprovingPersons(): bool
    {
        return in_array($this, [self::Approved, self::ApprovedOutside, self::Signed, self::PaperSigned], true);
    }

    public function excludesFromIncomplete(): bool
    {
        return $this->locksDocument()
            || $this === self::NotNeeded
            || $this === self::Cancelled;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }
}
