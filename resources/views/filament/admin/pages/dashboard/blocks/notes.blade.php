@php($blockId = 'notes')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--notes',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                    <header class="dash-col__header">
                        <span class="dash-col__title">Notes</span>
                        <div class="dash-col__header-actions">
                            <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('notes')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                            @if ($canTasks)
                                <button type="button" class="dash-col__header-btn" wire:click="mountAction('createNote')">
                                    New note
                                </button>
                            @endif
                            <span class="dash-col__count">{{ $canTasks ? $notes->count() : '—' }}</span>
                        </div>
                    </header>
                    <div class="dash-col__body">
                        @forelse ($notes as $row)
                            @php($note = $row['note'])
                            <div class="dash-row">
                                <a href="{{ $row['url'] }}" class="dash-row__main" style="text-decoration: none; color: inherit;">
                                    <div class="dash-row__title">{{ $note->title }}</div>
                                    <div class="dash-row__note">{{ $row['preview'] }}</div>
                                </a>
                                <div class="dash-row__side">
                                    <button
                                        type="button"
                                        class="dash-row__archive"
                                        wire:click="archiveNote({{ $note->getKey() }})"
                                        wire:confirm="Archive this note?"
                                    >
                                        Archive
                                    </button>
                                </div>
                            </div>
                        @empty
                            <div class="dash-col__empty">{{ $canTasks ? 'No notes' : 'No access' }}</div>
                        @endforelse
                    </div>
                    @if ($canTasks)
                        <div class="dash-col__footer">
                            <a href="{{ $this->notesUrl() }}">View more</a>
                        </div>
                    @endif
</div>
