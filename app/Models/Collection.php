<?php

namespace App\Models;

use App\Services\CollectionPricing;
use Database\Factories\CollectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Collection extends Model
{
    /** @use HasFactory<CollectionFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'supplier_id',
        'warehouse_id',
        'name',
        'price',
        'cost',
        'port_price',
        'agent_fee',
        'other_cost',
        'markup_percent',
        'country_of_origin',
        'warehouse_note',
        'auto_checked_order',
        'sharepoint_files',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'cost' => 'decimal:2',
            'port_price' => 'decimal:4',
            'agent_fee' => 'decimal:4',
            'other_cost' => 'decimal:4',
            'markup_percent' => 'decimal:2',
            'auto_checked_order' => 'boolean',
            'sharepoint_files' => 'array',
        ];
    }

    /**
     * Customers with restrict_collections see only their pivot rows.
     * Everyone else, including customers who still have all collections, is unchanged.
     *
     * @param  Builder<Collection>  $query
     * @return Builder<Collection>
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (! $user instanceof User || ! $user->hasRole(User::ROLE_CUSTOMER) || ! $user->restrict_collections) {
            return $query;
        }

        $ids = $user->visibleCollections()->pluck('collections.id');
        if ($ids->isEmpty()) {
            return $query->whereRaw('0 = 1');
        }

        return $query->whereIn($query->qualifyColumn('id'), $ids);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function visibleToCustomers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'collection_user');
    }

    public function hasSharepointFiles(): bool
    {
        return $this->storedSharepointFiles() !== [];
    }

    /**
     * @return list<array{name: string, path: string, item_id: ?string, web_url: ?string, uploaded_at: ?string}>
     */
    public function storedSharepointFiles(): array
    {
        if (! is_array($this->sharepoint_files)) {
            return [];
        }

        $files = [];
        foreach ($this->sharepoint_files as $file) {
            if (! is_array($file) || ! filled($file['path'] ?? null)) {
                continue;
            }

            $files[] = [
                'name' => filled($file['name'] ?? null)
                    ? (string) $file['name']
                    : basename(str_replace('\\', '/', (string) $file['path'])),
                'path' => (string) $file['path'],
                'item_id' => filled($file['item_id'] ?? null) ? (string) $file['item_id'] : null,
                'web_url' => filled($file['web_url'] ?? null) ? (string) $file['web_url'] : null,
                'uploaded_at' => filled($file['uploaded_at'] ?? null) ? (string) $file['uploaded_at'] : null,
            ];
        }

        return $files;
    }

    /**
     * @return list<array{name: string, url: ?string}>
     */
    public function sharepointFileLinks(): array
    {
        return array_map(
            fn (array $file): array => [
                'name' => $file['name'],
                'url' => $file['web_url'],
            ],
            $this->storedSharepointFiles(),
        );
    }

    /**
     * @return list<array{name: string, url: string}>
     */
    public function customerFileLinks(): array
    {
        $links = [];
        foreach ($this->storedSharepointFiles() as $index => $file) {
            if ($file['item_id'] === null) {
                continue;
            }

            $links[] = [
                'name' => $file['name'],
                'url' => route('collection-documents.file', ['collection' => $this, 'index' => $index]),
            ];
        }

        return $links;
    }

    public function applyPricingBreakdown(): void
    {
        $totals = CollectionPricing::syncTotals(
            $this->port_price !== null ? (float) $this->port_price : null,
            $this->agent_fee !== null ? (float) $this->agent_fee : null,
            $this->other_cost !== null ? (float) $this->other_cost : null,
            $this->markup_percent !== null ? (float) $this->markup_percent : null,
        );

        if ($totals['cost'] !== null) {
            $this->cost = $totals['cost'];
        }

        if ($totals['price'] !== null) {
            $this->price = $totals['price'];
        } elseif ($this->markup_percent !== null && $this->cost !== null) {
            $this->price = CollectionPricing::sellPrice(
                (float) $this->cost,
                (float) $this->markup_percent,
            );
        }
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function colors(): HasMany
    {
        return $this->hasMany(Color::class);
    }

    public function products(): HasManyThrough
    {
        return $this->hasManyThrough(Product::class, Color::class);
    }

    public function customerLevelPrices(): HasMany
    {
        return $this->hasMany(CustomerLevelPrice::class);
    }
}
