@php
    /** @var \App\Models\Document $record */
    $files = $record->attachedFileLinks();
@endphp

@if ($files === [])
    <span class="text-gray-400 dark:text-gray-500">—</span>
@else
    <span class="fi-document-view-file inline-flex max-w-[12rem] items-center gap-1 overflow-hidden whitespace-nowrap">
        @foreach ($files as $file)
            @if (filled($file['url'] ?? null))
                <a
                    href="{{ $file['url'] }}"
                    target="_blank"
                    rel="noopener"
                    title="{{ $file['name'] ?? 'Open file' }}"
                    class="inline-flex min-w-0 items-center gap-1 text-sm font-medium text-primary-600 hover:text-primary-500 hover:underline dark:text-primary-400"
                >
                    <x-heroicon-o-document-text class="h-4 w-4 shrink-0" />
                    <span class="truncate">{{ $file['name'] ?? 'Open' }}</span>
                </a>
            @else
                <span
                    title="{{ ($file['name'] ?? 'File').' (link unavailable)' }}"
                    class="inline-flex min-w-0 items-center gap-1 text-sm text-gray-400 dark:text-gray-500"
                >
                    <x-heroicon-o-document-text class="h-4 w-4 shrink-0" />
                    <span class="truncate">{{ $file['name'] ?? 'File' }}</span>
                </span>
            @endif
        @endforeach
    </span>
@endif
