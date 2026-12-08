@php($blockId = 'customer_late_payments')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--customer-late',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                    <header class="dash-col__header">
                        <span class="dash-col__title">Customer late payments</span>
                        <div class="dash-col__header-actions">
                            <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('customer_late_payments')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                            <span class="dash-col__count">{{ $canPayments ? $customerLatePayments->count() : '—' }}</span>
                        </div>
                    </header>
                    <div class="dash-col__body">
                        @forelse ($customerLatePayments as $row)
                            <a
                                href="{{ $row['url'] }}"
                                @class([
                                    'dash-row',
                                    'dash-row--late' => $row['late'],
                                ])
                            >
                                <div class="dash-row__main">
                                    <div class="dash-row__title">{{ $row['title'] }}</div>
                                    <div class="dash-row__note">
                                        {{ $row['note'] }}
                                        · {{ $row['amount'] }}
                                    </div>
                                </div>
                                <div class="dash-row__side">
                                    <span class="dash-row__meta">{{ $row['due'] ?? '—' }}</span>
                                    <span class="dash-row__badge">
                                        @if ($row['late'])
                                            <span class="dash-row__badge-mark">!</span>
                                        @endif
                                        {{ $row['badge'] }}
                                    </span>
                                </div>
                            </a>
                        @empty
                            <div class="dash-col__empty">{{ $canPayments ? 'No late payments' : 'No access' }}</div>
                        @endforelse
                    </div>
                    @if ($canPayments)
                        <div class="dash-col__footer">
                            <a href="{{ $this->latePaymentsUrl() }}">View more</a>
                        </div>
                    @endif
</div>
