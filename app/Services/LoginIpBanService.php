<?php

namespace App\Services;

use App\Enums\ActivityLogEvent;
use App\Filament\Admin\Auth\Login as AdminLogin;
use App\Filament\Customer\Auth\Login as CustomerLogin;
use App\Models\LoginIpBan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class LoginIpBanService
{
    public const MAX_FAILED_ATTEMPTS = 5;

    public function isBanned(?string $ip): bool
    {
        $ip = $this->normalizeIp($ip);

        if ($ip === null) {
            return false;
        }

        return LoginIpBan::query()
            ->where('ip_address', $ip)
            ->blocked()
            ->exists();
    }

    public function recordFailedAttempt(?string $ip, ?string $identifier = null): void
    {
        $ip = $this->normalizeIp($ip);

        if ($ip === null) {
            return;
        }

        $identifier = filled($identifier) ? substr(trim($identifier), 0, 255) : null;

        DB::transaction(function () use ($ip, $identifier): void {
            $ban = LoginIpBan::query()
                ->where('ip_address', $ip)
                ->lockForUpdate()
                ->first();

            if (! $ban instanceof LoginIpBan) {
                $ban = new LoginIpBan([
                    'ip_address' => $ip,
                    'failed_attempts' => 0,
                ]);
            }

            if ($ban->isBlocked()) {
                $ban->failed_attempts++;
                $ban->last_failed_at = now();
                $ban->last_identifier = $identifier ?? $ban->last_identifier;
                $ban->save();

                return;
            }

            if ($ban->unblocked_at !== null) {
                $ban->failed_attempts = 0;
                $ban->banned_at = null;
                $ban->unblocked_at = null;
                $ban->unblocked_by = null;
            }

            $ban->failed_attempts++;
            $ban->last_failed_at = now();
            $ban->last_identifier = $identifier ?? $ban->last_identifier;

            $shouldBan = $ban->failed_attempts >= self::MAX_FAILED_ATTEMPTS;

            if ($shouldBan) {
                $ban->banned_at = now();
                $ban->unblocked_at = null;
                $ban->unblocked_by = null;
            }

            $ban->save();

            if ($shouldBan) {
                ActivityLogger::log(
                    ActivityLogEvent::AuthLoginIpBanned,
                    'IP blocked after '.self::MAX_FAILED_ATTEMPTS.' failed sign-in attempts: '.$ip,
                    $ban,
                    [
                        'ip_address' => $ip,
                        'failed_attempts' => $ban->failed_attempts,
                        'identifier' => $ban->last_identifier,
                    ],
                    allowWithoutUser: true,
                );
            }
        });
    }

    public function recordSuccessfulLogin(?string $ip): void
    {
        $ip = $this->normalizeIp($ip);

        if ($ip === null) {
            return;
        }

        DB::transaction(function () use ($ip): void {
            $ban = LoginIpBan::query()
                ->where('ip_address', $ip)
                ->lockForUpdate()
                ->first();

            if (! $ban instanceof LoginIpBan || $ban->isBlocked() || $ban->failed_attempts === 0) {
                return;
            }

            $ban->failed_attempts = 0;
            $ban->save();
        });
    }

    public function unblock(LoginIpBan $ban, User $actor): void
    {
        if (! $actor->canUnblockLoginIps()) {
            abort(403);
        }

        if (! $ban->isBlocked()) {
            return;
        }

        $ban->forceFill([
            'unblocked_at' => now(),
            'unblocked_by' => $actor->getKey(),
            'failed_attempts' => 0,
        ])->save();

        $this->clearLoginRateLimiters($ban->ip_address);

        ActivityLogger::log(
            ActivityLogEvent::AuthLoginIpUnblocked,
            'IP unblocked: '.$ban->ip_address,
            $ban,
            [
                'ip_address' => $ban->ip_address,
            ],
            userId: $actor->getKey(),
        );
    }

    public function clearLoginRateLimiters(string $ip): void
    {
        foreach ([AdminLogin::class, CustomerLogin::class] as $component) {
            RateLimiter::clear('livewire-rate-limiter:'.sha1($component.'|authenticate|'.$ip));
        }
    }

    private function normalizeIp(?string $ip): ?string
    {
        $ip = is_string($ip) ? trim($ip) : '';

        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $ip;
    }
}
