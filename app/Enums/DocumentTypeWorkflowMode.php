<?php

namespace App\Enums;

enum DocumentTypeWorkflowMode: string
{
    case None = 'none';
    case Signature = 'signature';
    case Approval = 'approval';

    public function label(): string
    {
        return match ($this) {
            self::None => 'None',
            self::Signature => 'Signature',
            self::Approval => 'Approval',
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

    /**
     * @return array{signature_required: bool, approval_required: bool}
     */
    public function toFlags(): array
    {
        return match ($this) {
            self::Signature => [
                'signature_required' => true,
                'approval_required' => false,
            ],
            self::Approval => [
                'signature_required' => false,
                'approval_required' => true,
            ],
            self::None => [
                'signature_required' => false,
                'approval_required' => false,
            ],
        };
    }

    public static function fromFlags(bool $signatureRequired, bool $approvalRequired): self
    {
        if ($signatureRequired) {
            return self::Signature;
        }

        if ($approvalRequired) {
            return self::Approval;
        }

        return self::None;
    }
}
