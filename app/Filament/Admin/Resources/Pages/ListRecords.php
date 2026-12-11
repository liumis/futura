<?php

namespace App\Filament\Admin\Resources\Pages;

use Filament\Resources\Pages\ListRecords as BaseListRecords;
use Livewire\Attributes\Url;

/**
 * Admin list pages: keep table filters / search / sort / tab in the query string
 * with browser history so Back returns to the filtered list.
 */
class ListRecords extends BaseListRecords
{
    /**
     * @var array<string, mixed> | null
     */
    #[Url(as: 'filters', history: true)]
    public ?array $tableFilters = null;

    #[Url(as: 'grouping', history: true)]
    public ?string $tableGrouping = null;

    /**
     * @var ?string
     */
    #[Url(as: 'search', history: true)]
    public $tableSearch = '';

    #[Url(as: 'sort', history: true)]
    public ?string $tableSort = null;

    #[Url(as: 'tab', history: true)]
    public ?string $activeTab = null;
}
