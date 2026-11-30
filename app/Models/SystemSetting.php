<?php

namespace App\Models;

use App\Enums\SystemEmailType;
use App\Services\SystemMail;
use Illuminate\Database\Eloquent\Model;

class SystemSetting extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'email_test_mode',
        'default_from_email',
        'default_from_name',
        'email_toggles',
        'low_stock_alert_limit',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_test_mode' => 'boolean',
            'email_toggles' => 'array',
            'low_stock_alert_limit' => 'decimal:3',
        ];
    }

    public function lowStockAlertLimit(): float
    {
        return (float) ($this->low_stock_alert_limit ?? 0);
    }

    /**
     * @return array<string, bool>
     */
    public function emailToggles(): array
    {
        return array_merge(
            SystemEmailType::defaultToggles(),
            array_map(
                static fn (mixed $value): bool => (bool) $value,
                is_array($this->email_toggles) ? $this->email_toggles : [],
            ),
        );
    }

    public static function instance(): self
    {
        return static::query()->firstOrCreate([]);
    }

    protected static function booted(): void
    {
        static::saved(function (): void {
            SystemMail::clearCache();
        });

        static::deleted(function (): void {
            SystemMail::clearCache();
        });
    }
}
