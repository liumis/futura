<?php

namespace App\Services;

use App\Enums\SystemEmailType;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class SystemMail
{
    private const TOGGLES_CACHE_KEY = 'system_settings.email_toggles';

    private const FROM_CACHE_KEY = 'system_settings.default_from';

    public static function isTypeEnabled(SystemEmailType $type): bool
    {
        $toggles = self::toggles();

        return (bool) ($toggles[$type->value] ?? true);
    }

    public static function canSend(SystemEmailType $type): bool
    {
        return ! EmailTestMode::isEnabled() && self::isTypeEnabled($type);
    }

    public static function ensureCanSend(SystemEmailType $type): void
    {
        EmailTestMode::ensureCanSend();

        if (! self::isTypeEnabled($type)) {
            throw new RuntimeException(self::disabledMessage($type));
        }
    }

    public static function disabledMessage(SystemEmailType $type): string
    {
        return 'Email “'.$type->label().'” is turned off in System → Other.';
    }

    /**
     * @return array{address: string, name: string}
     */
    public static function defaultFrom(): array
    {
        return Cache::remember(self::FROM_CACHE_KEY, 3600, function (): array {
            $settings = SystemSetting::query()->first();

            $address = trim((string) ($settings !== null ? $settings->default_from_email : ''));
            $name = trim((string) ($settings !== null ? $settings->default_from_name : ''));

            if ($address === '') {
                $address = trim((string) config('mail.from.address', ''));
            }

            if ($name === '') {
                $name = trim((string) config('mail.from.name', ''));
            }

            if ($name === '') {
                $name = $address;
            }

            return [
                'address' => $address,
                'name' => $name,
            ];
        });
    }

    /**
     * Resolve From address/name with optional overrides, then system default, then auth user, then mail config.
     *
     * @return array{address: string, name: string}
     */
    public static function resolveFrom(?string $overrideEmail = null, ?string $overrideName = null, ?User $fallbackUser = null): array
    {
        $default = self::defaultFrom();
        $user = $fallbackUser ?? (auth()->user() instanceof User ? auth()->user() : null);

        $address = trim((string) ($overrideEmail ?? ''));
        if ($address === '') {
            $address = $default['address'];
        }
        if ($address === '' && $user instanceof User) {
            $address = trim((string) ($user->email ?? ''));
        }

        $name = trim((string) ($overrideName ?? ''));
        if ($name === '') {
            $name = $default['name'];
        }
        if ($name === '' && $user instanceof User) {
            $person = trim(implode(' ', array_filter([$user->name, $user->surname])));
            $name = $person !== '' ? $person : trim((string) ($user->email ?? ''));
        }
        if ($name === '') {
            $name = $address;
        }

        if ($address === '') {
            throw new RuntimeException('No From email is configured. Set System → Other → Default from email.');
        }

        return [
            'address' => $address,
            'name' => $name,
        ];
    }

    public static function applyFrom(mixed $message, ?string $overrideEmail = null, ?string $overrideName = null, ?User $fallbackUser = null): void
    {
        $from = self::resolveFrom($overrideEmail, $overrideName, $fallbackUser);
        $message->from($from['address'], $from['name']);
    }

    /**
     * @return array<string, bool>
     */
    public static function toggles(): array
    {
        return Cache::remember(self::TOGGLES_CACHE_KEY, 3600, function (): array {
            $stored = SystemSetting::query()->value('email_toggles');
            $stored = is_array($stored) ? $stored : [];

            return array_merge(SystemEmailType::defaultToggles(), array_map(
                static fn (mixed $value): bool => (bool) $value,
                $stored,
            ));
        });
    }

    public static function clearCache(): void
    {
        Cache::forget(self::TOGGLES_CACHE_KEY);
        Cache::forget(self::FROM_CACHE_KEY);
        EmailTestMode::clearCache();
    }
}
