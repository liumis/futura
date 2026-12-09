@php
    $files = $this->generatedReportFiles();
    $indexUrl = $this->generatedReportFilesIndexUrl();
@endphp

<section @class([
    'mt-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm ring-1 ring-gray-950/5 dark:border-gray-700 dark:bg-gray-900 dark:ring-white/10',
    $class ?? null,
])>
    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-gray-200 bg-gray-50/80 px-4 py-4 dark:border-gray-700 dark:bg-gray-800/40">
        <div class="min-w-0">
            <div class="flex items-center gap-2">
                <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-950/40 dark:text-primary-400">
                    <x-heroicon-o-document-duplicate class="h-4 w-4" />
                </span>
                <div>
                    <h3 class="text-sm font-semibold tracking-tight text-gray-950 dark:text-white">
                        Generated files
                    </h3>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        Saved PDFs in Documents / SharePoint
                    </p>
                </div>
            </div>
        </div>

        <a
            href="{{ $indexUrl }}"
            target="_blank"
            rel="noopener noreferrer"
            class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs font-medium text-gray-700 shadow-sm transition hover:bg-gray-50 hover:text-primary-600 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700 dark:hover:text-primary-400"
        >
            <x-heroicon-m-arrow-top-right-on-square class="h-3.5 w-3.5" />
            Open in Documents
        </a>
    </div>

    @if ($files->isEmpty())
        <div class="flex flex-col items-center justify-center gap-2 px-4 py-10 text-center">
            <span class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-gray-100 text-gray-400 dark:bg-gray-800 dark:text-gray-500">
                <x-heroicon-o-document class="h-5 w-5" />
            </span>
            <p class="text-sm text-gray-500 dark:text-gray-400">
                No generated file yet. Use <span class="font-medium text-gray-700 dark:text-gray-200">Generate PDF</span> to create one.
            </p>
        </div>
    @else
        <ul class="divide-y divide-gray-100 dark:divide-gray-800" role="list">
            @foreach ($files as $file)
                <li @class([
                    'flex flex-wrap items-center justify-between gap-3 px-4 py-3.5 transition',
                    'bg-primary-50/50 dark:bg-primary-950/20' => ($file['is_period'] ?? false),
                    'hover:bg-gray-50/80 dark:hover:bg-gray-800/40' => ! ($file['is_period'] ?? false),
                ])>
                    <div class="flex min-w-0 items-start gap-3">
                        <span @class([
                            'mt-0.5 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg',
                            'bg-primary-100 text-primary-700 dark:bg-primary-900/60 dark:text-primary-300' => ($file['is_period'] ?? false),
                            'bg-rose-50 text-rose-600 dark:bg-rose-950/40 dark:text-rose-400' => ! ($file['is_period'] ?? false),
                        ])>
                            <x-heroicon-o-document-text class="h-4 w-4" />
                        </span>

                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <a
                                    href="{{ $file['edit_url'] }}"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="truncate text-sm font-semibold text-gray-950 hover:text-primary-600 dark:text-white dark:hover:text-primary-400"
                                >
                                    {{ $file['name'] }}
                                </a>
                                @if ($file['is_period'] ?? false)
                                    <span class="inline-flex items-center rounded-md bg-primary-100 px-1.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-primary-700 dark:bg-primary-900/50 dark:text-primary-300">
                                        Selected period
                                    </span>
                                @endif
                            </div>
                            <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-gray-500 dark:text-gray-400">
                                <span class="inline-flex items-center gap-1">
                                    <x-heroicon-m-calendar-days class="h-3.5 w-3.5" />
                                    {{ $file['document_date'] ?: '—' }}
                                </span>
                                <span class="text-gray-300 dark:text-gray-600">·</span>
                                <span class="inline-flex items-center gap-1">
                                    <x-heroicon-m-user class="h-3.5 w-3.5" />
                                    {{ $file['uploader'] }}
                                </span>
                                @if (filled($file['created_at'] ?? null))
                                    <span class="text-gray-300 dark:text-gray-600">·</span>
                                    <span class="inline-flex items-center gap-1 tabular-nums">
                                        <x-heroicon-m-clock class="h-3.5 w-3.5" />
                                        {{ $file['created_at'] }}
                                    </span>
                                @endif
                            </p>
                        </div>
                    </div>

                    <div class="flex shrink-0 flex-wrap items-center gap-2">
                        @if (filled($file['file_url'] ?? null))
                            <a
                                href="{{ $file['file_url'] }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-2.5 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-primary-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
                            >
                                <x-heroicon-m-arrow-down-tray class="h-3.5 w-3.5" />
                                Open file
                            </a>
                        @endif
                        <a
                            href="{{ $file['edit_url'] }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs font-medium text-gray-700 shadow-sm transition hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            <x-heroicon-m-folder-open class="h-3.5 w-3.5" />
                            Document
                        </a>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
