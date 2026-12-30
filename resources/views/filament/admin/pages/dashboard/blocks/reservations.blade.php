@php($blockId = 'reservations')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--reservations',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                <header class="dash-col__header">
                    <span class="dash-col__title">Reservations</span>
                    <div class="dash-col__header-actions">
                    <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('reservations')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                    <span class="dash-col__count">{{ $canOrders ? $reservations->count() : '—' }}</span>
                </div>
                </header>
                <div class="dash-col__body">
                    @forelse ($reservations as $row)
                        @php($reservation = $row['reservation'])
                        <a
                            href="{{ $row['url'] }}"
                            @class([
                                'dash-row',
                                'dash-row--pending' => $row['open'],
                            ])
                        >
                            <div class="dash-row__main">
                                <div class="dash-row__title">
                                    {{ $reservation->user?->company_name ?: ($reservation->user?->name ?: ('Reservation #'.$reservation->getKey())) }}
                                </div>
                                <div class="dash-row__note">
                                    #{{ $reservation->getKey() }}
                                    · {{ $this->formatMoney($reservation->amount) }}
                                </div>
                            </div>
                            <div class="dash-row__side">
                                <span class="dash-row__meta">
                                    {{ $reservation->created_at?->format('Y-m-d') }}
                                </span>
                                <span class="dash-row__status">{{ $row['status'] }}</span>
                            </div>
                        </a>
                    @empty
                        <div class="dash-col__empty">{{ $canOrders ? 'No reservations' : 'No access' }}</div>
                    @endforelse
                </div>
                @if ($canOrders)
                    <div class="dash-col__footer">
                        <a href="{{ $this->reservationsUrl() }}">View more</a>
                    </div>
                @endif
</div>
