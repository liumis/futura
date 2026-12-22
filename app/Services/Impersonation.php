<?php

namespace App\Services;

use App\Enums\ActivityLogEvent;
use App\Models\Employee;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use RuntimeException;
use Throwable;

class Impersonation
{
    public const SESSION_KEY = 'impersonator_id';

    private static bool $accountSwitch = false;

    public static function isImpersonating(): bool
    {
        return self::impersonator() instanceof User;
    }

    public static function isAccountSwitch(): bool
    {
        return self::$accountSwitch;
    }

    public static function impersonatorId(): ?int
    {
        $id = session(self::SESSION_KEY);

        return is_numeric($id) ? (int) $id : null;
    }

    public static function impersonator(): ?User
    {
        $id = self::impersonatorId();

        if ($id === null) {
            return null;
        }

        $user = User::query()->find($id);

        return $user instanceof User ? $user : null;
    }

    /**
     * @return array<int, string>
     */
    public static function targetOptions(): array
    {
        return User::query()
            ->orderBy('surname')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => self::canImpersonate($user))
            ->mapWithKeys(fn (User $user): array => [
                (int) $user->getKey() => trim($user->displayName().' ('.$user->email.')'),
            ])
            ->all();
    }

    public static function canImpersonate(User $target): bool
    {
        if (self::impersonatorId() !== null) {
            return false;
        }

        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->isActive() || ! $actor->isAdmin()) {
            return false;
        }

        if ((int) $actor->getKey() === (int) $target->getKey() || $target->trashed()) {
            return false;
        }

        return self::canOpenAdminPanel($target);
    }

    public static function start(User $target): void
    {
        if (self::impersonatorId() !== null) {
            throw new RuntimeException('You are already viewing the system as another user. Return to your account first.');
        }

        $actor = auth()->user();

        if (! $actor instanceof User || ! $actor->isActive() || ! $actor->isAdmin()) {
            throw new RuntimeException('Only an administrator can log in as another user.');
        }

        if ((int) $actor->getKey() === (int) $target->getKey()) {
            throw new RuntimeException('You are already signed in as this user.');
        }

        if ($target->trashed() || ! self::canOpenAdminPanel($target)) {
            throw new RuntimeException('This user cannot open the admin panel.');
        }

        $adminId = (int) $actor->getKey();

        session()->put(self::SESSION_KEY, $adminId);
        self::loginForAccountSwitch($target);
        session()->regenerate();
        self::syncSessionPasswordHash();

        ActivityLogger::log(
            ActivityLogEvent::AuthImpersonationStarted,
            'Started viewing the system as '.$target->displayName().' ('.$target->email.').',
            $target,
            [
                'target_user_id' => (int) $target->getKey(),
                'target_name' => $target->displayName(),
                'target_email' => $target->email,
            ],
            userId: $adminId,
        );
    }

    public static function stop(): ?User
    {
        $admin = self::impersonator();

        if (! $admin instanceof User || ! $admin->isActive() || ! $admin->isAdmin()) {
            if (self::impersonatorId() !== null) {
                self::forceEnd();
            }

            $current = auth()->user();

            return $current instanceof User ? $current : null;
        }

        $target = auth()->user();
        $targetLabel = $target instanceof User
            ? $target->displayName().' ('.$target->email.')'
            : 'another user';

        ActivityLogger::log(
            ActivityLogEvent::AuthImpersonationStopped,
            'Stopped viewing the system as '.$targetLabel.'.',
            $target instanceof User ? $target : null,
            $target instanceof User ? [
                'target_user_id' => (int) $target->getKey(),
                'target_name' => $target->displayName(),
                'target_email' => $target->email,
            ] : [],
            userId: (int) $admin->getKey(),
        );

        session()->forget(self::SESSION_KEY);
        self::loginForAccountSwitch($admin);
        session()->regenerate();
        self::syncSessionPasswordHash();

        return $admin;
    }

    public static function forceEnd(): void
    {
        $adminId = self::impersonatorId();
        $admin = $adminId === null ? null : User::query()->find($adminId);

        session()->forget(self::SESSION_KEY);

        ActivityLogger::log(
            ActivityLogEvent::AuthImpersonationStopped,
            'Impersonation ended because the administrator session was no longer valid.',
            null,
            [],
            userId: $admin instanceof User ? (int) $admin->getKey() : null,
            allowWithoutUser: true,
        );

        Auth::logout();

        if (session()->isStarted()) {
            session()->invalidate();
            session()->regenerateToken();
        }
    }

    public static function userForEmployee(Employee $employee): ?User
    {
        $employee->loadMissing('user');

        if ($employee->user instanceof User) {
            return $employee->user;
        }

        $emails = collect([$employee->email, $employee->company_email])
            ->map(fn (mixed $email): string => mb_strtolower(trim((string) $email)))
            ->filter(fn (string $email): bool => $email !== '')
            ->unique()
            ->values();

        if ($emails->isNotEmpty()) {
            $matches = User::query()
                ->where(function ($query) use ($emails): void {
                    foreach ($emails as $email) {
                        $query->orWhereRaw('LOWER(email) = ?', [$email]);
                    }
                })
                ->get();

            if ($matches->count() === 1) {
                return $matches->first();
            }

            if ($matches->count() > 1) {
                return null;
            }
        }

        $name = mb_strtolower($employee->fullName());

        if ($name === '') {
            return null;
        }

        $named = User::query()
            ->get()
            ->filter(fn (User $user): bool => mb_strtolower($user->fullName()) === $name)
            ->values();

        return $named->count() === 1 ? $named->first() : null;
    }

    /**
     * Livewire impersonation does not run Filament AuthenticateSession, so the
     * next panel request would see the previous user's password hash and log out.
     */
    private static function loginForAccountSwitch(User $user): void
    {
        self::$accountSwitch = true;

        try {
            Auth::login($user);
        } finally {
            self::$accountSwitch = false;
        }
    }

    private static function syncSessionPasswordHash(): void
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return;
        }

        $passwordHash = $user->getAuthPassword();

        try {
            $passwordHash = Auth::guard()->hashPasswordForCookie($passwordHash);
        } catch (\BadMethodCallException) {
        }

        session()->put('password_hash_'.Auth::getDefaultDriver(), $passwordHash);
    }

    private static function canOpenAdminPanel(User $target): bool
    {
        if (! $target->isActive()) {
            return false;
        }

        try {
            return $target->canAccessPanel(Filament::getPanel('admin'));
        } catch (Throwable) {
            return false;
        }
    }
}
