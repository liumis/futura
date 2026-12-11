<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DirectoryContactStage extends Model
{
    /**
     * Soft washes for the board columns (same family as dashboard presets).
     *
     * @return list<string>
     */
    public static function colorPresets(): array
    {
        return [
            '#E4EDF7', // steel blue
            '#E5EAF5', // indigo
            '#EDE8F4', // violet
            '#E6F0E5', // sage
            '#E3F0EC', // teal
            '#F5EFDA', // paper
            '#F5E6D3', // amber
            '#F3E9E3', // peach
            '#F5E4E6', // rose
            '#ECEAF0', // cool gray
        ];
    }

    /**
     * Named presets for the stage form select.
     *
     * @return array<string, string>
     */
    public static function namedColorPresets(): array
    {
        return [
            'Steel blue' => '#E4EDF7',
            'Indigo' => '#E5EAF5',
            'Violet' => '#EDE8F4',
            'Sage' => '#E6F0E5',
            'Teal' => '#E3F0EC',
            'Paper' => '#F5EFDA',
            'Amber' => '#F5E6D3',
            'Peach' => '#F3E9E3',
            'Rose' => '#F5E4E6',
            'Cool gray' => '#ECEAF0',
        ];
    }

    /**
     * Semantic starting colors for known CRM stages.
     *
     * @return array<string, string>
     */
    public static function semanticColors(): array
    {
        return [
            'new & never contacted' => '#ECEAF0',
            'new' => '#E4EDF7',
            'email sent' => '#EDE8F4',
            'not interested' => '#F5E4E6',
            'catalog' => '#E3F0EC',
            'contact later' => '#F5E6D3',
            'buying' => '#E6F0E5',
        ];
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'color',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $stage): void {
            if ($stage->sort_order === null || (int) $stage->sort_order <= 0) {
                $stage->sort_order = (int) static::query()->max('sort_order') + 1;
            }

            if (! filled($stage->color)) {
                $stage->color = self::defaultColorForName(
                    (string) $stage->name,
                    max(0, (int) $stage->sort_order - 1),
                );
            } else {
                $stage->color = self::normalizeColor($stage->color)
                    ?? self::defaultColorForName((string) $stage->name);
            }
        });

        static::updating(function (self $stage): void {
            if (! $stage->isDirty('color')) {
                return;
            }

            $stage->color = self::normalizeColor($stage->color)
                ?? self::defaultColorForName((string) $stage->name, max(0, (int) $stage->sort_order - 1));
        });
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(DirectoryContact::class);
    }

    public static function defaultName(): string
    {
        return 'New';
    }

    public static function default(): self
    {
        $existing = static::query()
            ->whereRaw('LOWER(name) = ?', [strtolower(self::defaultName())])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();

        if ($existing) {
            return $existing;
        }

        return static::query()->create([
            'name' => self::defaultName(),
            'color' => self::defaultColorForName(self::defaultName()),
            'sort_order' => 1,
        ]);
    }

    public static function defaultId(): int
    {
        return (int) self::default()->getKey();
    }

    public static function defaultColorForName(?string $name, ?int $index = null): string
    {
        $key = Str::lower(trim((string) $name));
        $semantic = self::semanticColors();

        if ($key !== '' && isset($semantic[$key])) {
            return $semantic[$key];
        }

        $presets = self::colorPresets();

        if ($index === null) {
            $index = (int) static::query()->count();
        }

        return $presets[$index % count($presets)];
    }

    public static function normalizeColor(mixed $color): ?string
    {
        if (! is_string($color)) {
            return null;
        }

        $color = strtoupper(trim($color));

        if ($color === '') {
            return null;
        }

        if (preg_match('/^#([A-F0-9]{3})$/', $color, $m) === 1) {
            $hex = $m[1];
            $color = '#'.$hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        if (preg_match('/^#([A-F0-9]{6})$/', $color) !== 1) {
            return null;
        }

        return $color;
    }

    public function resolvedColor(): string
    {
        return self::normalizeColor($this->color)
            ?? self::defaultColorForName($this->name, max(0, (int) $this->sort_order - 1));
    }
};
