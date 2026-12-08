<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NavigationGroup extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'color',
        'sort',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(NavigationItem::class, 'group_id');
    }
}