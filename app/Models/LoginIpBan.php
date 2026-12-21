<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoginIpBan extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'ip_address',
        'failed_attempts',
        'last_identifier',
        'last_failed_at',
        'banned_at',
        'unblocked_at',
        'unblocked_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'failed_attempts' => 'integer',
            'last_failed_at' => 'datetime',
            'banned_at' => 'datetime',
            'unblocked_at' => 'datetime',
        ];
    }

    public function unblockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unblocked_by');
    }

    public function isBlocked(): bool
    {
        return $this->banned_at !== null && $this->unblocked_at === null;
    }

    /**
     * @param  Builder<LoginIpBan>  $query
     * @return Builder<LoginIpBan>
     */
    public function scopeBlocked(Builder $query): Builder
    {
        return $query->whereNotNull('banned_at')->whereNull('unblocked_at');
    }
}
