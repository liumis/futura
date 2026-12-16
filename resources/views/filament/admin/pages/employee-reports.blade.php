<x-filament-panels::page>
    <section class="fi-report-filters">
        <div class="fi-report-filters__header">
            <div class="fi-report-filters__heading min-w-0">
                <h2 class="fi-report-filters__title">Payroll reports</h2>
                <p class="fi-report-filters__description">
                    DU journal, GPM313, SAM and GPM312 — open a report below.
                </p>
            </div>
        </div>
        <div class="fi-report-filters__body">
            <ul class="grid gap-3 sm:grid-cols-2">
                @foreach ($this->reportLinks() as $link)
                    <li>
                        <a
                            href="{{ $link['url'] }}"
                            class="block rounded-xl border border-gray-200 bg-white px-4 py-4 shadow-sm transition hover:border-primary-300 hover:bg-primary-50/40 dark:border-gray-700 dark:bg-gray-900 dark:hover:border-primary-500/40 dark:hover:bg-primary-950/20"
                        >
                            <div class="text-sm font-semibold text-gray-950 dark:text-white">
                                {{ $link['label'] }}
                            </div>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                {{ $link['description'] }}
                            </p>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>
</x-filament-panels::page>
