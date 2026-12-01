<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerShippingAddress extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'label',
        'company_name',
        'company_code',
        'company_vat',
        'address',
        'email',
        'phone',
        'source',
        'is_default',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        static::saving(function (self $address): void {
            if ($address->is_default) {
                static::query()
                    ->where('user_id', $address->user_id)
                    ->when($address->exists, fn ($q) => $q->whereKeyNot($address->getKey()))
                    ->update(['is_default' => false]);
            }
        });

        static::saved(function (self $address): void {
            static::withoutEvents(function () use ($address): void {
                $address->ensureSingleDefault();
                $address->syncLegacyShippingField();
            });
        });

        static::deleted(function (self $address): void {
            static::withoutEvents(function () use ($address): void {
                $address->ensureSingleDefault();
                $address->syncLegacyShippingField();
            });
        });
    }

    public function ensureSingleDefault(): void
    {
        $query = static::query()->where('user_id', $this->user_id);
        $count = (clone $query)->count();

        if ($count === 0) {
            return;
        }

        if ($count === 1) {
            (clone $query)->update(['is_default' => true]);

            return;
        }

        if (! (clone $query)->where('is_default', true)->exists()) {
            (clone $query)->orderBy('id')->limit(1)->update(['is_default' => true]);
        }
    }

    public function syncLegacyShippingField(): void
    {
        $user = User::query()->find($this->user_id);
        if ($user === null) {
            return;
        }

        $default = static::query()
            ->where('user_id', $this->user_id)
            ->where('is_default', true)
            ->first()
            ?? static::query()->where('user_id', $this->user_id)->orderBy('id')->first();

        $user->forceFill([
            'company_shipping_address' => $default?->address,
        ])->saveQuietly();
    }
}
