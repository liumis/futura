@php
    $previewUrl = $url ?? null;
    $previewHtml = $html ?? null;
    $periodLabel = $periodLabel ?? null;
    $employeeCount = $employeeCount ?? null;
@endphp

<div class="timesheet-preview">
    <div class="timesheet-preview__chrome">
        <div class="timesheet-preview__brand">
            <img
                src="{{ asset('images/logo-futura-textiles.svg') }}"
                alt="futura textiles"
                class="timesheet-preview__logo"
            >
            <div class="timesheet-preview__copy">
                <p class="timesheet-preview__eyebrow">futura textiles</p>
                <h3 class="timesheet-preview__title">Mėnesinio darbo laiko apskaitos žiniaraštis</h3>
                <p class="timesheet-preview__meta">
                    Preview · A4 landscape
                    @if (filled($periodLabel))
                        · {{ $periodLabel }}
                    @endif
                    @if ($employeeCount)
                        · {{ $employeeCount }} {{ $employeeCount === 1 ? 'employee' : 'employees' }}
                    @endif
                </p>
            </div>
        </div>

        @if (filled($previewUrl))
            <a
                href="{{ $previewUrl }}"
                target="_blank"
                rel="noopener noreferrer"
                class="timesheet-preview__open"
            >
                Open in new tab
            </a>
        @endif
    </div>

    <div class="timesheet-preview__stage">
        @if (filled($previewHtml))
            <div class="timesheet-preview__paper">
                <iframe
                    srcdoc="{{ $previewHtml }}"
                    title="Timesheet preview"
                    class="timesheet-preview__frame timesheet-preview__frame--html"
                ></iframe>
            </div>
        @elseif (filled($previewUrl))
            <iframe
                src="{{ $previewUrl }}"
                title="Timesheet PDF preview"
                class="timesheet-preview__frame"
            ></iframe>
        @else
            <p class="timesheet-preview__empty">No PDF preview is available yet.</p>
        @endif
    </div>
</div>

<style>
    .timesheet-preview {
        --ft-ink: #222222;
        --ft-accent: #EB8027;
        --ft-paper: #F7F5F2;
        --ft-line: #D6D0C8;
        display: flex;
        flex-direction: column;
        gap: 0.75rem;
    }

    .timesheet-preview__chrome {
        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        justify-content: space-between;
        gap: 0.75rem 1.25rem;
        padding-bottom: 0.75rem;
        border-bottom: 2px solid var(--ft-ink);
    }

    .timesheet-preview__brand {
        display: flex;
        align-items: center;
        gap: 0.85rem;
        min-width: 0;
    }

    .timesheet-preview__logo {
        height: 1.35rem;
        width: auto;
        flex-shrink: 0;
    }

    .timesheet-preview__eyebrow {
        margin: 0;
        font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
        font-size: 0.65rem;
        letter-spacing: 0.16em;
        text-transform: lowercase;
        color: var(--ft-accent);
    }

    .timesheet-preview__title {
        margin: 0.1rem 0 0;
        font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
        font-size: 0.95rem;
        font-weight: 600;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        color: var(--ft-ink);
        line-height: 1.25;
    }

    .timesheet-preview__meta {
        margin: 0.2rem 0 0;
        font-size: 0.75rem;
        color: #6B6B6B;
    }

    .timesheet-preview__open {
        font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
        font-size: 0.75rem;
        font-weight: 600;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        text-decoration: none;
        color: var(--ft-ink);
        border-bottom: 1px solid var(--ft-accent);
        padding-bottom: 1px;
    }

    .timesheet-preview__open:hover {
        color: var(--ft-accent);
    }

    .timesheet-preview__stage {
        background:
            linear-gradient(180deg, #EFEAE3 0%, var(--ft-paper) 120px);
        border: 1px solid var(--ft-line);
        border-radius: 0.35rem;
        padding: 0.85rem;
        box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.7);
    }

    .timesheet-preview__frame {
        display: block;
        width: 100%;
        height: min(72vh, 52rem);
        border: 1px solid #222222;
        background: #ffffff;
        box-shadow: 0 10px 28px rgba(34, 34, 34, 0.12);
    }

    .timesheet-preview__paper {
        overflow-x: auto;
    }

    /* A4 landscape sheet: 297mm wide, 6mm @page margins applied as padding inside the frame. */
    .timesheet-preview__frame--html {
        width: 297mm;
        max-width: none;
        min-height: 210mm;
        margin: 0 auto;
    }

    .timesheet-preview__empty {
        margin: 0;
        padding: 3rem 1rem;
        text-align: center;
        color: #6B6B6B;
        font-size: 0.875rem;
    }
</style>
