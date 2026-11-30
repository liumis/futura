<?php

namespace App\Services;

use App\Enums\SystemEmailType;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Cache;

class EmailTestMode
{
    private const CACHE_KEY = 'system_settings.email_test_mode';

    public static function isEnabled(): bool
    {
        return (bool) Cache::remember(self::CACHE_KEY, 3600, function (): bool {
            return (bool) SystemSetting::query()->value('email_test_mode');
        });
    }

    public static function clearCache(): bool
    {
        return Cache::forget(self::CACHE_KEY);
    }

    public static function blockedMessage(): string
    {
        return 'Emails are in test mode. No email was sent.';
    }

    public static function ensureCanSend(): void
    {
        if (self::isEnabled()) {
            throw new \RuntimeException(self::blockedMessage());
        }
    }

    /**
     * Topbar status when sending is fully or partially blocked.
     */
    public static function bannerMessage(): ?string
    {
        if (self::isEnabled()) {
            return 'Emails are in test mode — nothing is sending';
        }

        $sending = [];
        foreach (SystemEmailType::cases() as $type) {
            if (SystemMail::isTypeEnabled($type)) {
                $sending[] = $type->label();
            }
        }

        $total = count(SystemEmailType::cases());
        $sendingCount = count($sending);

        if ($sendingCount === $total) {
            return null;
        }

        if ($sendingCount === 0) {
            return 'Emails are in test mode — nothing is sending';
        }

        $listed = array_slice($sending, 0, 4);
        $remaining = $sendingCount - count($listed);
        $list = implode(', ', $listed);
        if ($remaining > 0) {
            $list .= ' +'.$remaining.' more';
        }

        return 'Some emails are in test mode — only '.$list.' are sending';
    }
}
