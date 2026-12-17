@php($blockId = 'new_documents')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--new-documents',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                <header class="dash-col__header">
                    <span class="dash-col__title">New documents</span>
                    <div class="dash-col__header-actions">
                        <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('new_documents')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                        <span class="dash-col__count">{{ $canDocuments ? $newDocuments->count() : '—' }}</span>
                    </div>
                </header>
                <div class="dash-col__body">
                    @forelse ($newDocuments as $row)
                        @php($document = $row['document'])
                        <a
                            href="{{ $row['url'] }}"
                            @class([
                                'dash-row',
                                'dash-row--pending' => $row['pending'],
                            ])
                        >
                            <div class="dash-row__main">
                                <div class="dash-row__title">{{ $document->name ?: 'Untitled' }}</div>
                                <div class="dash-row__note">{{ $row['note'] }}</div>
                            </div>
                            <div class="dash-row__side">
                                <span class="dash-row__meta">{{ $row['meta'] }}</span>
                                <span class="dash-row__status">{{ $row['pending'] ? 'Open' : 'Approved' }}</span>
                            </div>
                        </a>
                    @empty
                        <div class="dash-col__empty">{{ $canDocuments ? 'No documents yet' : 'No access' }}</div>
                    @endforelse
                </div>
                @if ($canDocuments)
                    <div class="dash-col__footer">
                        <a href="{{ $this->documentsUrl() }}">View more</a>
                    </div>
                @endif
</div>
