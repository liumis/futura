@php($blockId = 'notifications')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--notifications',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                    <header class="dash-col__header">
                        <span class="dash-col__title">Notifications</span>
                        <div class="dash-col__header-actions">
                            <button type="button" class="dash-col__header-btn" wire:click="mountAction('sendDirectMessage')" title="Send message" aria-label="Send message">
                                Send
                            </button>
                            <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('notifications')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                            <span class="dash-col__count">{{ $notifications->count() }}</span>
                        </div>
                    </header>
                    <div class="dash-col__body">
                        @forelse ($notifications as $row)
                            @php($data = $row['data'])
                            @php($url = $data['url'] ?? $this->notificationsUrl())
                            @php($notification = $row['notification'])
                            <div
                                @class([
                                    'dash-row',
                                    'dash-row--alert' => $row['unread'],
                                    'dash-row--viewed' => ! $row['unread'],
                                ])
                            >
                                <a href="{{ $url }}" class="dash-row__main" style="text-decoration: none; color: inherit;">
                                    <div class="dash-row__title">
                                        {{ $data['title'] ?? $data['message'] ?? 'Notification' }}
                                    </div>
                                    @if (! empty($data['body']))
                                        <div class="dash-row__note">{{ \Illuminate\Support\Str::limit((string) $data['body'], 80) }}</div>
                                    @endif
                                </a>
                                <div class="dash-row__side">
                                    <span class="dash-row__meta">{{ $notification->created_at?->format('Y-m-d') }}</span>
                                    @if ($row['badge'])
                                        <span @class([
                                            'dash-row__badge',
                                            'dash-row__badge--viewed' => ! $row['unread'],
                                        ])>
                                            @if ($row['unread'])
                                                <span class="dash-row__badge-mark">!</span>
                                            @endif
                                            {{ $row['badge'] }}
                                        </span>
                                    @endif
                                    @if ($row['unread'])
                                        <button
                                            type="button"
                                            class="dash-row__dismiss"
                                            title="Mark as viewed"
                                            aria-label="Mark as viewed"
                                            wire:click="dismissNotification('{{ $notification->getKey() }}')"
                                        >
                                            ×
                                        </button>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <div class="dash-col__empty">No notifications</div>
                        @endforelse
                    </div>
                    <div class="dash-col__footer">
                        <a href="{{ $this->notificationsUrl() }}">View more</a>
                    </div>
</div>
