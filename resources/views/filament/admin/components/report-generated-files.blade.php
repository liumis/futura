@php
    $files = $this->generatedReportFiles();
    $indexUrl = $this->generatedReportFilesIndexUrl();
@endphp

<section @class(['fi-report-generated-files', $class ?? 'mt-6'])>
    <div class="fi-report-generated-files__header">
        <div class="fi-report-generated-files__heading min-w-0">
            <h3 class="fi-report-generated-files__title">Generated files</h3>
            <p class="fi-report-generated-files__description">
                Already saved PDFs of this report in Documents / SharePoint.
            </p>
        </div>
        <div class="fi-report-generated-files__actions shrink-0">
            <a
                href="{{ $indexUrl }}"
                target="_blank"
                rel="noopener noreferrer"
                class="fi-report-generated-files__all-link"
            >
                Open in Documents
            </a>
        </div>
    </div>

    @if ($files->isEmpty())
        <div class="fi-report-generated-files__empty">
            No generated file yet. Use Generate PDF to create one.
        </div>
    @else
        <ul class="fi-report-generated-files__list" role="list">
            @foreach ($files as $file)
                <li @class([
                    'fi-report-generated-files__item',
                    'fi-report-generated-files__item--period' => ($file['is_period'] ?? false),
                ])>
                    <div class="fi-report-generated-files__meta min-w-0">
                        <div class="fi-report-generated-files__name-row">
                            <a
                                href="{{ $file['edit_url'] }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="fi-report-generated-files__name"
                            >
                                {{ $file['name'] }}
                            </a>
                            @if ($file['is_period'] ?? false)
                                <span class="fi-report-generated-files__badge">Selected period</span>
                            @endif
                        </div>
                        <p class="fi-report-generated-files__sub">
                            {{ $file['document_date'] ?: '—' }}
                            · {{ $file['uploader'] }}
                            @if (filled($file['created_at'] ?? null))
                                · {{ $file['created_at'] }}
                            @endif
                        </p>
                    </div>
                    <div class="fi-report-generated-files__item-actions shrink-0">
                        @if (filled($file['file_url'] ?? null))
                            <a
                                href="{{ $file['file_url'] }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="fi-report-generated-files__file-link"
                            >
                                Open file
                            </a>
                        @endif
                        <a
                            href="{{ $file['edit_url'] }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="fi-report-generated-files__doc-link"
                        >
                            Document
                        </a>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
