@php($blockId = 'orders')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--orders',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                <header class="dash-col__header">
                    <span class="dash-col__title">Orders</span>
                    <div class="dash-col__header-actions">
                    <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('orders')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                    <span class="dash-col__count">{{ $canOrders ? $orders->count() : '—' }}</span>
                </div>
                </header>
                <div class="dash-col__body">
                    @forelse ($orders as $row)
                        @php($order = $row['order'])
                        <a
                            href="{{ $row['url'] }}"
                            @class([
                                'dash-row',
                                'dash-row--pending' => $row['pending'],
                            ])
                        >
                            <div class="dash-row__main">
                                <div class="dash-row__title">
                                    {{ $order->user?->company_name ?: ($order->name ?: ('Order #'.$order->getKey())) }}
                                </div>
                                <div class="dash-row__note">
                                    #{{ $order->getKey() }}
                                    · {{ $this->formatMoney($order->amount) }}
                                </div>
                            </div>
                            <div class="dash-row__side">
                                <span class="dash-row__meta">
                                    {{ $order->order_date?->format('Y-m-d') ?? $order->created_at?->format('Y-m-d') }}
                                </span>
                                <span class="dash-row__status">{{ $row['status'] }}</span>
                            </div>
                        </a>
                    @empty
                        <div class="dash-col__empty">{{ $canOrders ? 'No orders' : 'No access' }}</div>
                    @endforelse
                </div>
                @if ($canOrders)
                    <div class="dash-col__footer">
                        <a href="{{ $this->ordersUrl() }}">View more</a>
                    </div>
                @endif
</div>
