@php($blockId = 'stock_alerts')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--stock',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                <header class="dash-col__header">
                    <span class="dash-col__title">Stock alerts</span>
                    <div class="dash-col__header-actions">
                    <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('stock_alerts')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                    <span class="dash-col__count">{{ $canStock ? $stock->count() : '—' }}</span>
                </div>
                </header>
                <div class="dash-col__body">
                    @forelse ($stock as $row)
                        @php($color = $row['color'])
                        @php($tag = filled($row['url']) ? 'a' : 'div')
                        <{{ $tag }}
                            @if (filled($row['url'])) href="{{ $row['url'] }}" @endif
                            class="dash-row dash-row--late"
                        >
                            <div class="dash-row__main">
                                <div class="dash-row__title">
                                    {{ $color->color_name }}
                                    @if ($color->color_code)
                                        ({{ $color->color_code }})
                                    @endif
                                </div>
                                <div class="dash-row__note">
                                    {{ $color->collection?->name }}
                                    · {{ $this->formatMeters($row['meters']) }} / {{ (int) $color->recommended_stock }} m
                                </div>
                            </div>
                            <div class="dash-row__side">
                                <span class="dash-row__badge">
                                    <span class="dash-row__badge-mark">!</span>
                                    {{ $row['badge'] }}
                                </span>
                            </div>
                        </{{ $tag }}>
                    @empty
                        <div class="dash-col__empty">{{ $canStock ? 'No stock alerts' : 'No access' }}</div>
                    @endforelse
                </div>
                @if ($canStock)
                    <div class="dash-col__footer">
                        @if ($this->canSeeModule(\App\Enums\AdminModule::WarehouseShipping))
                            <button type="button" wire:click="mountAction('createLowStockOrder')">
                                Create new order
                            </button>
                        @else
                            <span></span>
                        @endif
                        <a href="{{ $this->lowStockUrl() }}">View more</a>
                    </div>
                @endif
</div>
