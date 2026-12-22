<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class UniqueUserEmail implements ValidationRule
{
    public function __construct(private readonly int|string|null $ignoreUserId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $existing = User::withTrashed()
            ->whereRaw('LOWER(email) = ?', [strtolower(trim($value))])
            ->when(
                $this->ignoreUserId !== null,
                fn ($query) => $query->whereKeyNot($this->ignoreUserId),
            )
            ->first();

        if (! $existing instanceof User) {
            return;
        }

        if ($existing->trashed()) {
            $fail('This email is already used by a deleted user.');

            return;
        }

        if (! $existing->isActive()) {
            $fail('This email is already used by an inactive user.');

            return;
        }

        $fail('This email is already used by an active user.');
    }
}
