<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NavigationItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'item_key',
        'visible',
        'sort',
        'custom_label',
        'group_id',
        'is_landing',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visible' => 'boolean',
            'sort' => 'integer',
            'is_landing' => 'boolean',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(NavigationGroup::class, 'group_id');
    }
}