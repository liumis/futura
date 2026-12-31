@php($blockId = 'cargos')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--cargos',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                    <header class="dash-col__header">
                        <span class="dash-col__title">Incoming cargos</span>
                        <div class="dash-col__header-actions">
                            <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('cargos')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                            <span class="dash-col__count">{{ $canCargos ? $cargos->count() : '—' }}</span>
                        </div>
                    </header>
                    <div class="dash-col__body">
                        @forelse ($cargos as $row)
                            @php($cargo = $row['cargo'])
                            <a
                                href="{{ $row['url'] }}"
                                @class([
                                    'dash-row',
                                    'dash-row--late' => $row['late'],
                                    'dash-row--soon' => $row['approaching'] && ! $row['late'],
                                ])
                            >
                                <div class="dash-row__main">
                                    <div class="dash-row__title">
                                        #{{ $cargo->getKey() }}
                                        @if ($cargo->supplier?->name)
                                            {{ $cargo->supplier->name }}
                                        @endif
                                    </div>
                                    <div class="dash-row__note">
                                        {{ $cargo->status?->getLabel() }}
                                        @if ($cargo->estimated_arrival)
                                            · {{ \App\Support\DateFormats::arrival($cargo->estimated_arrival) }}
                                        @endif
                                    </div>
                                </div>
                                <div class="dash-row__side">
                                    <span class="dash-row__meta">{{ $row['label'] }}</span>
                                    @if ($row['badge'])
                                        <span class="dash-row__badge">
                                            @if ($row['late'])
                                                <span class="dash-row__badge-mark">!</span>
                                            @endif
                                            {{ $row['badge'] }}
                                        </span>
                                    @endif
                                </div>
                            </a>
                        @empty
                            <div class="dash-col__empty">{{ $canCargos ? 'No incoming cargos' : 'No access' }}</div>
                        @endforelse
                    </div>
                    @if ($canCargos)
                        <div class="dash-col__footer">
                            <a href="{{ $this->cargosUrl() }}">View more</a>
                        </div>
                    @endif
</div>
