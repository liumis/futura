@php($blockId = 'missing_approvals')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--missing-approvals',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                    <header class="dash-col__header">
                        <span class="dash-col__title">Missing approvals</span>
                        <div class="dash-col__header-actions">
                            <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('missing_approvals')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                            <span class="dash-col__count">{{ $canDocuments ? $missingApprovals->count() : '—' }}</span>
                        </div>
                    </header>
                    <div class="dash-col__body">
                        @forelse ($missingApprovals as $row)
                            @php($document = $row['document'])
                            <a
                                href="{{ $row['url'] }}"
                                @class([
                                    'dash-row',
                                    'dash-row--pending' => $row['pending'],
                                ])
                            >
                                <div class="dash-row__main">
                                    <div class="dash-row__title">{{ $document->name }}</div>
                                    <div class="dash-row__note">{{ $row['note'] }}</div>
                                </div>
                                <div class="dash-row__side">
                                    <span class="dash-row__meta">{{ $row['meta'] ?? '—' }}</span>
                                    <span class="dash-row__badge">
                                        <span class="dash-row__badge-mark">!</span>
                                        {{ $row['badge'] }}
                                    </span>
                                </div>
                            </a>
                        @empty
                            <div class="dash-col__empty">{{ $canDocuments ? 'Nothing waiting for you' : 'No access' }}</div>
                        @endforelse
                    </div>
                    @if ($canDocuments)
                        <div class="dash-col__footer">
                            <a href="{{ $this->incompleteDocumentsUrl() }}">View more</a>
                        </div>
                    @endif
</div>
