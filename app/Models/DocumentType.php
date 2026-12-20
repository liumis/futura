<?php

namespace App\Models;

use App\Enums\DocumentTypeRequiredSigner;
use App\Enums\DocumentTypeWorkflowMode;
use App\Services\DocumentNoApprovalNeeded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

class DocumentType extends Model
{
    protected static function booted(): void
    {
        static::saving(function (DocumentType $type): void {
            if (! Schema::hasColumn($type->getTable(), 'required_signers')) {
                unset($type->attributes['required_signers'], $type->attributes['signature_required'], $type->attributes['approval_required']);

                return;
            }

            // Signature and approval are mutually exclusive; signature wins.
            if ($type->signature_required && $type->approval_required) {
                $type->attributes['approval_required'] = false;
            }
        });

        static::updating(function (DocumentType $type): void {
            if (! Schema::hasColumn($type->getTable(), 'signature_required')) {
                return;
            }

            self::$workflowWasNone[(int) $type->getKey()] = DocumentTypeWorkflowMode::fromFlags(
                (bool) $type->getOriginal('signature_required'),
                (bool) $type->getOriginal('approval_required'),
            ) === DocumentTypeWorkflowMode::None;
        });

        static::saved(function (DocumentType $type): void {
            $id = (int) $type->getKey();
            $wasNone = self::$workflowWasNone[$id] ?? false;
            unset(self::$workflowWasNone[$id]);

            DocumentNoApprovalNeeded::syncType(
                $type,
                $wasNone && $type->workflowMode() !== DocumentTypeWorkflowMode::None,
            );
        });
    }

    /**
     * @var array<int, bool>
     */
    private static array $workflowWasNone = [];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'group_by_year',
        'periodical_signature_needed',
        'periodical_signature_months',
        'signature_required',
        'approval_required',
        'required_signers',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'group_by_year' => 'boolean',
            'periodical_signature_needed' => 'boolean',
            'periodical_signature_months' => 'integer',
            'signature_required' => 'boolean',
            'approval_required' => 'boolean',
            'required_signers' => 'array',
        ];
    }

    /**
     * @return list<DocumentTypeRequiredSigner>
     */
    public function requiredSignerEnums(): array
    {
        $stored = $this->attributes['required_signers'] ?? null;

        if (is_string($stored) && $stored !== '') {
            $decoded = json_decode($stored, true);
            $items = is_array($decoded) ? $decoded : [];
        } elseif (is_array($stored)) {
            $items = $stored;
        } else {
            $casted = $this->getAttributeFromArray('required_signers');
            $items = is_array($casted) ? $casted : [];
        }

        if ($items === []) {
            return [];
        }

        $signers = [];
        foreach ($items as $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }

            $signer = DocumentTypeRequiredSigner::tryFrom($value);
            if ($signer !== null) {
                $signers[$signer->value] = $signer;
            }
        }

        return array_values($signers);
    }

    /**
     * @return list<string>
     */
    public function requiredSignerLabels(): array
    {
        return array_map(
            fn (DocumentTypeRequiredSigner $signer): string => $signer->label(),
            $this->requiredSignerEnums(),
        );
    }

    /**
     * People listed in required_signers apply to signature or approval,
     * depending on which exclusive flag is enabled.
     */
    public function requiresAssignedPeople(): bool
    {
        return $this->workflowMode() !== DocumentTypeWorkflowMode::None;
    }

    public function workflowMode(): DocumentTypeWorkflowMode
    {
        return DocumentTypeWorkflowMode::fromFlags(
            (bool) $this->signature_required,
            (bool) $this->approval_required,
        );
    }

    public function applyWorkflowMode(DocumentTypeWorkflowMode|string $mode): void
    {
        if (is_string($mode)) {
            $mode = DocumentTypeWorkflowMode::tryFrom($mode) ?? DocumentTypeWorkflowMode::None;
        }

        $this->forceFill($mode->toFlags())->save();
    }

    /**
     * Periodical signature is derived from months:
     * - 0 => not needed
     * - >0 => needed every N months
     */
    public function setPeriodicalSignatureMonthsAttribute(mixed $value): void
    {
        $value = (int) ($value ?? 0);

        if ($value < 0) {
            $value = 0;
        }

        $this->attributes['periodical_signature_months'] = $value;
        $this->attributes['periodical_signature_needed'] = $value > 0;
    }

    public function setSignatureRequiredAttribute(mixed $value): void
    {
        $required = (bool) $value;
        $this->attributes['signature_required'] = $required;

        if ($required && Schema::hasColumn($this->getTable(), 'approval_required')) {
            $this->attributes['approval_required'] = false;
        }
    }

    public function setApprovalRequiredAttribute(mixed $value): void
    {
        $required = (bool) $value;

        if ($required && (bool) ($this->attributes['signature_required'] ?? false)) {
            // Signature is higher priority — keep approval off.
            $this->attributes['approval_required'] = false;

            return;
        }

        $this->attributes['approval_required'] = $required;
    }

    public function setRequiredSignersAttribute(mixed $value): void
    {
        if (! Schema::hasColumn($this->getTable(), 'required_signers')) {
            return;
        }

        if (! is_array($value) || $value === []) {
            $this->attributes['required_signers'] = null;

            return;
        }

        $normalized = [];
        foreach ($value as $item) {
            $raw = $item instanceof DocumentTypeRequiredSigner
                ? $item->value
                : (is_string($item) ? $item : null);

            if ($raw === null || $raw === '') {
                continue;
            }

            if (DocumentTypeRequiredSigner::tryFrom($raw) === null) {
                continue;
            }

            $normalized[] = $raw;
        }

        $normalized = array_values(array_unique($normalized));
        $this->attributes['required_signers'] = $normalized === []
            ? null
            : json_encode($normalized);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }
}
