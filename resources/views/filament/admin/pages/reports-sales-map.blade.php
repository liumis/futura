<x-filament-panels::page>
    @php($report = $this->report())

    <section class="fi-report-filters">
        <div class="fi-report-filters__header">
            <h2 class="fi-report-filters__title">Filters</h2>
            <p class="fi-report-filters__description">
                Sold meters by customer country. Average month divides the period total by the number of months. Average / population (millions) divides that monthly average by population in millions.
            </p>
        </div>
        <div class="fi-report-filters__body">
            {{ $this->form }}
        </div>
    </section>

    @include('filament.admin.components.report-stat-summary', [
        'title' => $report['title'],
        'description' => $report['period_label'].' · '.$report['metric_label'],
        'footer' => $report['orders'].' order(s) · '.count($report['countries']).' mapped countr'.(count($report['countries']) === 1 ? 'y' : 'ies').'.',
        'stats' => [
            ['label' => 'Orders', 'value' => number_format($report['orders'])],
            ['label' => 'Countries', 'value' => number_format(count($report['countries']))],
            ['label' => 'Total meters', 'value' => number_format($report['grand_meters'], 2, '.', ' ').' m'],
            ['label' => 'Average meters / month', 'value' => number_format($report['grand_avg_meters'], 2, '.', ' ').' m', 'emphasis' => true],
        ],
        'class' => 'mt-6',
    ])

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" data-navigate-track>
    <script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js" data-navigate-track></script>

    <div
        wire:key="sales-map-{{ $report['metric'] }}-{{ $report['from'] }}-{{ $report['until'] }}-{{ md5(json_encode($report['countries'])) }}"
        class="mt-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm ring-1 ring-gray-950/5 dark:border-gray-700 dark:bg-gray-900 dark:ring-white/10"
        wire:ignore
        x-data="salesMapPage()"
        x-init="init()"
    >
        <script type="application/json" x-ref="salesMapJson">@json($report)</script>
        <div x-ref="map" class="h-[32rem] w-full"></div>
    </div>

    <div class="mt-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-900">
        <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-800/40">
                <tr>
                    <th class="px-3 py-2 text-left font-medium text-gray-500">Country</th>
                    <th class="px-3 py-2 text-right font-medium text-gray-500">Population</th>
                    <th class="px-3 py-2 text-right font-medium text-gray-500">Meters</th>
                    <th class="px-3 py-2 text-right font-medium text-gray-500">Avg / month</th>
                    <th class="px-3 py-2 text-right font-medium text-gray-500">Avg / population (millions)</th>
                    <th class="px-3 py-2 text-right font-medium text-gray-500">Customers</th>
                    <th class="px-3 py-2 text-right font-medium text-gray-500">Orders</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @forelse ($report['countries'] as $country)
                    <tr>
                        <td class="px-3 py-2">{{ $country['name'] }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ $country['population'] !== null ? number_format($country['population']) : '—' }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ number_format($country['meters'], 2, '.', ' ') }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ number_format($country['avg_meters'], 2, '.', ' ') }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ \App\Services\SalesMapReportBuilder::formatPerMillion($country['per_million']) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ number_format($country['customers']) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ number_format($country['orders']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-3 py-6 text-center text-gray-500">No mapped sales in this period.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($report['unmatched'] !== [])
        <p class="mt-3 text-sm text-gray-500">
            Not on the map:
            {{ collect($report['unmatched'])->map(fn (array $row): string => $row['name'].' ('.number_format($row['meters'], 2, '.', ' ').' m)')->implode(', ') }}
        </p>
    @endif

    <script>
        function salesMapPage() {
            return {
                map: null,
                init() {
                    const start = () => {
                        if (typeof window.L === 'undefined') {
                            setTimeout(start, 100);
                            return;
                        }
                        this.render();
                    };
                    start();
                },
                render() {
                    const report = JSON.parse(this.$refs.salesMapJson.textContent || '{}');
                    const rows = Array.isArray(report.countries) ? report.countries : [];
                    const byIso = {};
                    let max = 0;
                    rows.forEach((row) => {
                        if (!row.iso_code) {
                            return;
                        }
                        byIso[String(row.iso_code).toUpperCase()] = row;
                        if (row.value !== null) {
                            max = Math.max(max, Number(row.value) || 0);
                        }
                    });

                    if (this.map) {
                        this.map.remove();
                        this.map = null;
                    }

                    this.map = L.map(this.$refs.map, { worldCopyJump: true, minZoom: 2 }).setView([48, 18], 4);
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                        attribution: '&copy; OpenStreetMap',
                        maxZoom: 8,
                    }).addTo(this.map);

                    fetch(@json(asset('geo/sales-countries.geojson')))
                        .then((response) => response.json())
                        .then((geo) => {
                            L.geoJSON(geo, {
                                style: (feature) => {
                                    const iso = String(feature.properties?.iso_a2 || '').toUpperCase();
                                    const row = byIso[iso];
                                    const hasSales = Boolean(row) && Number(row.meters) > 0;
                                    const value = hasSales && row.value !== null ? Number(row.value) || 0 : 0;
                                    const intensity = max > 0 && value > 0 ? value / max : 0;
                                    return {
                                        color: '#4b5563',
                                        weight: 1,
                                        fillColor: hasSales && value > 0 ? this.color(intensity) : '#9ca3af',
                                        fillOpacity: hasSales && value > 0 ? 0.78 : 0.62,
                                    };
                                },
                                onEachFeature: (feature, layer) => {
                                    const iso = String(feature.properties?.iso_a2 || '').toUpperCase();
                                    const row = byIso[iso];
                                    const name = row?.name || feature.properties?.name || iso;
                                    if (!row || Number(row.meters) <= 0) {
                                        layer.bindTooltip(
                                            '<strong>' + name + '</strong><br>'
                                            + 'Avg / month: 0.00 m<br>'
                                            + 'Customers: 0'
                                        );
                                        return;
                                    }
                                    const population = row.population ? Number(row.population).toLocaleString('en-US') : '—';
                                    const perMillion = row.per_million === null || row.per_million === undefined
                                        ? '—'
                                        : Number(row.per_million).toFixed(2) + ' m / mln';
                                    layer.bindTooltip(
                                        '<strong>' + name + '</strong><br>'
                                        + 'Avg / month: ' + Number(row.avg_meters).toFixed(2) + ' m<br>'
                                        + 'Population: ' + population + '<br>'
                                        + 'Avg / population (millions): ' + perMillion + '<br>'
                                        + 'Customers: ' + Number(row.customers || 0)
                                    );
                                },
                            }).addTo(this.map);
                            setTimeout(() => this.map.invalidateSize(), 50);
                        });
                },
                color(intensity) {
                    const t = Math.max(0, Math.min(1, intensity));
                    const r = Math.round(254 - (254 - 153) * t);
                    const g = Math.round(240 - (240 - 27) * t);
                    const b = Math.round(217 - (217 - 27) * t);
                    return 'rgb(' + r + ',' + g + ',' + b + ')';
                },
            };
        }
    </script>
</x-filament-panels::page>
