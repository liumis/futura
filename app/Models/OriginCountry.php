<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OriginCountry extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'iso_code',
        'population',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'population' => 'integer',
        ];
    }

    /**
     * Country options keyed by name (values are stored as the country name).
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return static::query()->orderBy('name')->pluck('name', 'name')->all();
    }

    public function destinations(): HasMany
    {
        return $this->hasMany(Destination::class);
    }
}
