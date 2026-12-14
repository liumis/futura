@php
    $back = \App\Support\AdminBackLink::current();
@endphp

@if (is_array($back))
    <a
        href="{{ $back['url'] }}"
        class="fi-topbar-back"
        title="{{ $back['label'] !== '' ? 'Back to '.$back['label'] : 'Back' }}"
    >
        @svg('heroicon-o-arrow-left', 'fi-topbar-back__icon')
        <span>Back</span>
    </a>
@endif
