<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Shareholder extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'company_code',
        'certificate_number',
        'certificate_issued_at',
        'shares_count',
        'share_nominal_value',
        'shareholder_percentage',
        'email',
        'phone',
        'bank_account',
        'share_certificate_document_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'certificate_issued_at' => 'date',
            'shares_count' => 'integer',
            'share_nominal_value' => 'decimal:2',
            'shareholder_percentage' => 'decimal:2',
        ];
    }

    public function dividends(): HasMany
    {
        return $this->hasMany(Dividend::class);
    }

    public function shareCertificateDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'share_certificate_document_id');
    }

    public function isSoleShareholder(): bool
    {
        return (float) $this->shareholder_percentage >= 100.0;
    }

    /**
     * Keep this record as the sole 100% shareholder; remove or zero others.
     */
    public function makeSoleShareholder(bool $deleteOthers = true): void
    {
        DB::transaction(function () use ($deleteOthers): void {
            $this->forceFill([
                'shareholder_percentage' => 100,
            ])->save();

            $others = static::query()->whereKeyNot($this->getKey());

            if ($deleteOthers) {
                $others->delete();

                return;
            }

            $others->update(['shareholder_percentage' => 0]);
        });
    }
}
