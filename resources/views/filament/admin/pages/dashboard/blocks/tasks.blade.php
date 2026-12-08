@php($blockId = 'tasks')
@php($collapsed = $collapsedBlocks[$blockId] ?? false)
@php($blockBg = $blockBackgrounds[$blockId] ?? null)
<div
    @class([
        'dash-stack-block',
        'dash-stack-block--tasks',
        'is-collapsed' => $collapsed,
    ])
    data-dash-block="{{ $blockId }}"
    @if ($blockBg) style="--dash-block-bg: {{ $blockBg }}" @endif
>

                    <header class="dash-col__header">
                        <span class="dash-col__title">Tasks</span>
                        <div class="dash-col__header-actions">
                            <button type="button" class="dash-col__collapse" wire:click="toggleDashboardBlock('tasks')" title="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-label="{{ $collapsed ? 'Expand' : 'Collapse' }}" aria-expanded="{{ $collapsed ? 'false' : 'true' }}">{{ $collapsed ? '+' : '−' }}</button>
                            @if ($canTasks)
                                <button type="button" class="dash-col__header-btn" wire:click="mountAction('createTask')">
                                    New task
                                </button>
                            @endif
                            <span class="dash-col__count">{{ $canTasks ? $tasks->count() : '—' }}</span>
                        </div>
                    </header>
                    <div class="dash-col__body">
                        @forelse ($tasks as $row)
                            @php($todo = $row['todo'])
                            <div
                                role="link"
                                tabindex="0"
                                x-data="{ clickTimer: null }"
                                @click="
                                    if (clickTimer) { clearTimeout(clickTimer); clickTimer = null; return; }
                                    clickTimer = setTimeout(() => {
                                        window.location.href = @js($row['url']);
                                        clickTimer = null;
                                    }, 250);
                                "
                                @dblclick.prevent="
                                    if (clickTimer) { clearTimeout(clickTimer); clickTimer = null; }
                                    $wire.mountAction('editTask', { todoId: {{ $todo->getKey() }} });
                                "
                                @keydown.enter.prevent="window.location.href = @js($row['url'])"
                                @class([
                                    'dash-row',
                                    'dash-row--late' => $row['late'],
                                    'dash-row--soon' => $row['approaching'] && ! $row['late'],
                                ])
                            >
                                <div class="dash-row__main">
                                    <div class="dash-row__title">{{ $todo->title }}</div>
                                    @if ($todo->responsible || $todo->project)
                                        <div class="dash-row__note">
                                            {{ collect([$todo->responsible?->fullName(), $todo->project?->name])->filter()->implode(' · ') }}
                                        </div>
                                    @endif
                                </div>
                                <div class="dash-row__side">
                                    <div class="dash-row__side-top">
                                        <span class="dash-row__meta">{{ $todo->deadline?->format('Y-m-d') ?? '—' }}</span>
                                        <button
                                            type="button"
                                            class="dash-row__dismiss"
                                            title="Mark as Done"
                                            aria-label="Mark as Done"
                                            @click.stop.prevent
                                            wire:click.stop="markTaskDone({{ $todo->getKey() }})"
                                            wire:confirm="Mark this task as Done?"
                                        >
                                            ×
                                        </button>
                                    </div>
                                    @if ($row['badge'])
                                        <span class="dash-row__badge">
                                            @if ($row['late'])
                                                <span class="dash-row__badge-mark">!</span>
                                            @endif
                                            {{ $row['badge'] }}
                                        </span>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <div class="dash-col__empty">{{ $canTasks ? 'No open tasks' : 'No access' }}</div>
                        @endforelse
                    </div>
                    @if ($canTasks)
                        <div class="dash-col__footer">
                            <a href="{{ $this->tasksUrl() }}">View more</a>
                        </div>
                    @endif
</div>
