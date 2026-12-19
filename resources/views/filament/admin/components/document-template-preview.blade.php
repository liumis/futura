@php
    use App\Support\DocumentTemplatePreview;

    $fields = is_array($fields ?? null) ? $fields : [];
    $rows = DocumentTemplatePreview::rows($fields);
    $sampleVars = DocumentTemplatePreview::sampleVars();
@endphp

<div class="space-y-4">
    <p class="text-sm text-gray-500 dark:text-gray-400">
        Live preview with sample placeholders. Leave a wording field to refresh.
    </p>

    <div class="flex flex-wrap gap-2">
        @foreach ($sampleVars as $key => $value)
            <span class="inline-flex items-center gap-1 rounded-md bg-gray-100 px-2 py-1 text-xs text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                <code class="font-mono">{{ '{'.'{'.$key.'}'.'}' }}</code>
                <span class="text-gray-400">→</span>
                <span>{{ $value }}</span>
            </span>
        @endforeach
    </div>

    <div class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-900">
        @if ($rows === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">No wording fields to preview yet.</p>
        @else
            <div class="space-y-5">
                @foreach ($rows as $row)
                    <div>
                        <div class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">
                            {{ $row['label'] }}
                        </div>
                        @if ($row['prose'])
                            @if ($row['lt'] !== '')
                                <p class="whitespace-pre-wrap text-sm leading-relaxed text-gray-900 dark:text-gray-100">{{ $row['lt'] }}</p>
                            @endif
                            @if ($row['en'] !== '' && $row['en'] !== $row['lt'])
                                <p class="mt-1 whitespace-pre-wrap text-sm leading-relaxed text-gray-600 dark:text-gray-300">{{ $row['en'] }}</p>
                            @endif
                        @else
                            <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $row['bilingual'] }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
