@php($blockId = 'never_contacts')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--never-contacts',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                    <header class="dash-col__header">
                        <span class="dash-col__title">New and never contacted</span>
                        <div class="dash-col__header-actions">
                            <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('never_contacts')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                            <span class="dash-col__count">{{ $canContacts ? $neverContacts->count() : '—' }}</span>
                        </div>
                    </header>
                    <div class="dash-col__body">
                        @forelse ($neverContacts as $row)
                            @php($contact = $row['contact'])
                            <a href="{{ $row['url'] }}" class="dash-row">
                                <div class="dash-row__main">
                                    <div class="dash-row__title">{{ $contact->company_name }}</div>
                                    @if ($contact->country || $contact->type)
                                        <div class="dash-row__note">
                                            {{ collect([$contact->country, $contact->type])->filter()->implode(' · ') }}
                                        </div>
                                    @endif
                                </div>
                                <div class="dash-row__side">
                                    <span class="dash-row__meta">{{ $contact->created_at?->format('Y-m-d') ?? '—' }}</span>
                                </div>
                            </a>
                        @empty
                            <div class="dash-col__empty">{{ $canContacts ? 'No new contacts.' : 'No access' }}</div>
                        @endforelse
                    </div>
                    @if ($canContacts)
                        <div class="dash-col__footer">
                            <a href="{{ \App\Filament\Admin\Resources\DirectoryContacts\DirectoryContactResource::getUrl('index') }}">Directory contacts</a>
                        </div>
                    @endif
</div>
