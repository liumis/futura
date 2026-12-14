<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>Mėnesinio darbo laiko apskaitos žiniaraštis</title>
    <style>
        @page { margin: 6mm 6mm 6mm; size: A4 landscape; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: #000000;
            font-family: DejaVu Sans, sans-serif;
            font-size: 8px;
            line-height: 1.2;
        }
        .branding {
            width: 100%;
            margin-bottom: 3px;
            table-layout: fixed;
            border-bottom: 1.2pt solid #000000;
            padding-bottom: 3px;
        }
        .branding td {
            border: none;
            vertical-align: middle;
            padding: 0;
        }
        .branding .logo-cell {
            width: 30mm;
        }
        .branding .info-cell {
            width: 42mm;
        }
        .branding .logo-cell img {
            max-height: 11mm;
            max-width: 28mm;
        }
        .branding .info-cell {
            text-align: center;
        }
        .company {
            font-size: 9px;
            font-weight: 700;
            margin: 0 0 1px;
            color: #000000;
        }
        .company-meta {
            font-size: 7px;
            color: #333333;
            margin: 0;
        }
        .period-mark {
            color: #000000;
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }
        .title {
            font-size: 12px;
            font-weight: 700;
            text-align: center;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            margin: 6px 0 6px;
            color: #000000;
        }
        .period {
            width: 100%;
            margin-bottom: 4px;
        }
        .period td {
            border: none;
            font-size: 7px;
            padding: 0 4px 3px 0;
        }
        table.sheet {
            width: 277.8mm; /* sum of $columnWidths */
            border-collapse: collapse;
        }
        .sheet th,
        .sheet td {
            border: 0.5pt solid #000000;
            vertical-align: middle;
            text-align: center;
            padding: 1px;
            color: #000000;
        }
        .sheet th {
            font-size: 6px;
            font-weight: 700;
            background: #E6E6E6;
            line-height: 1.15;
        }
        .sheet thead th {
            padding: 2px 1px;
        }
        .sheet tr.sizer td {
            border: none;
            height: 0;
            padding: 0;
            font-size: 0;
            line-height: 0;
        }
        .sheet thead th.day-number {
            font-size: 7.5px;
        }
        .sheet td.cell-text {
            font-size: 7.5px;
            line-height: 1.2;
            text-align: left;
            padding: 2px 3px;
        }
        .sheet td.cell-name .line {
            display: block;
            white-space: nowrap;
        }
        .sheet td.cell-day,
        .sheet td.cell-num {
            font-size: 7.5px;
            line-height: 1;
            height: 7mm;
            padding: 0;
        }
        /* Greyscale so weekends / holidays stay distinguishable on a black & white printer. */
        .weekend { background: #F0F0F0; }
        .holiday { background: #D6D6D6; }
        th.weekend { background: #D6D6D6; }
        th.holiday { background: #BDBDBD; }
        .legend-wrap {
            margin-top: 8px;
        }
        .legend-title {
            font-size: 8px;
            font-weight: 700;
            margin: 0 0 3px;
            color: #000000;
        }
        table.legend {
            border-collapse: collapse;
        }
        .legend th,
        .legend td {
            border: 0.5pt solid #000000;
            text-align: center;
            vertical-align: middle;
            height: 7mm;
            padding: 0;
            font-size: 7.5px;
            color: #000000;
        }
        .legend th { background: #E6E6E6; font-weight: 700; }
        .legend .label { width: 24mm; text-align: left; padding: 0 3px; background: #E6E6E6; font-weight: 700; font-size: 7px; }
    </style>
</head>
<body>
    {{-- Branded header: logo left, company info centre, period right --}}
    <table class="branding">
        <tr>
            <td class="logo-cell">
                @if (!empty($logoDataUri))
                    <img src="{{ $logoDataUri }}" alt="logo">
                @endif
            </td>
            <td class="info-cell">
                <div class="company">{{ $companyName }}@if (filled($companyId)),<br>{{ $t['company_code'] }} {{ $companyId }}@endif</div>
                @if (filled($companyAddress))
                    <div class="company-meta">{{ $companyAddress }}</div>
                @endif
                @if (filled($companyEmail) || filled($companyPhone))
                    <div class="company-meta">
                        @if (filled($companyEmail)){{ $companyEmail }}@endif
                        @if (filled($companyEmail) && filled($companyPhone)) &nbsp;·&nbsp; @endif
                        @if (filled($companyPhone)){{ $companyPhone }}@endif
                    </div>
                @endif
            </td>
            <td style="width: 40mm; text-align: right; vertical-align: bottom;">
                <span class="period-mark">{{ $year }} m. {{ $monthName }}</span>
            </td>
        </tr>
    </table>

    <div class="title">{{ $t['title'] }}</div>

    <table class="period" style="display:none">
        <tr>
            <td style="width: 50%;">{{ $year }} m.</td>
            <td style="width: 50%; text-align: right;">{{ $monthName }}</td>
        </tr>
    </table>

    @php
        $columnWidths = array_merge([5, 6, 24, 28, 8, 9], array_fill(0, 31, 4.0), array_fill(0, 9, 8.2));
    @endphp
    <table class="sheet">
        <colgroup>
            {{-- A4 landscape printable width is ~285mm. --}}
            @foreach ($columnWidths as $width)
                <col style="width: {{ $width }}mm">
            @endforeach
        </colgroup>
        <thead>
            {{-- dompdf ignores colgroup widths when the header uses rowspan/colspan; this row fixes them. --}}
            <tr class="sizer">
                @foreach ($columnWidths as $width)
                    <td style="width: {{ $width }}mm"></td>
                @endforeach
            </tr>
            <tr>
                <th rowspan="2">{{ $t['row_no'] }}</th>
                <th rowspan="2">{{ $t['table_no'] }}</th>
                <th rowspan="2">{{ $t['name'] }}</th>
                <th rowspan="2">{{ $t['position'] }}</th>
                <th rowspan="2">{{ $t['schedule_no'] }}</th>
                <th rowspan="2">{{ $t['planned_hours'] }}</th>
                <th colspan="31">{{ $t['days'] }}</th>
                <th colspan="7">{{ $t['worked_month'] }}</th>
                <th colspan="2">{{ $t['absence'] }}</th>
            </tr>
            <tr>
                @foreach ($days as $day)
                    <th class="day-number @if ($day['is_holiday']) holiday @elseif ($day['is_weekend']) weekend @endif">
                        {{ $day['number'] }}
                    </th>
                @endforeach
                <th>{{ $t['days_short'] }}</th>
                <th>{{ $t['hours'] }}</th>
                <th>{{ $t['night'] }}</th>
                <th>{{ $t['overtime'] }}</th>
                <th>{{ $t['on_call'] }}</th>
                <th>{{ $t['rest_days'] }}</th>
                <th>{{ $t['holiday_days'] }}</th>
                <th>{{ $t['absence_days'] }}</th>
                <th>{{ $t['absence_hours'] }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="cell-num">{{ $row['row_number'] }}</td>
                    <td class="cell-num">{{ $row['table_number'] }}</td>
                    <td class="cell-text cell-name"><span class="line">{{ $row['name'] }}</span><span class="line">{{ $row['surname'] }}</span></td>
                    <td class="cell-text cell-position">{{ $row['position'] }}</td>
                    <td class="cell-num">{{ $row['schedule_number'] }}</td>
                    <td class="cell-num">{{ $row['planned_hours'] }}</td>
                    @foreach ($row['cells'] as $index => $cell)
                        @php $day = $days[$index]; @endphp
                        <td class="cell-day @if ($day['is_holiday'] || ($cell['kind'] ?? '') === 'holiday') holiday @elseif ($day['is_weekend'] || ($cell['kind'] ?? '') === 'rest') weekend @endif">
                            {{ $cell['text'] }}
                        </td>
                    @endforeach
                    <td class="cell-num">{{ $row['worked_days'] }}</td>
                    <td class="cell-num">{{ $row['worked_hours'] }}</td>
                    <td class="cell-num">{{ $row['night_hours'] }}</td>
                    <td class="cell-num">{{ $row['overtime_hours'] }}</td>
                    <td class="cell-num">{{ $row['on_call_hours'] }}</td>
                    <td class="cell-num">{{ $row['rest_day_hours'] }}</td>
                    <td class="cell-num">{{ $row['holiday_work_hours'] }}</td>
                    <td class="cell-num">{{ $row['absence_days'] }}</td>
                    <td class="cell-num">{{ $row['absence_hours'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="46">{{ $t['no_employees'] }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="legend-wrap">
        <div class="legend-title">{{ $t['legend_title'] }}</div>
        <table class="legend" style="width: {{ 24 + 7 * count($legendCodes) }}mm">
            <colgroup>
                <col style="width: 24mm">
                @foreach ($legendCodes as $code)
                    <col style="width: 7mm">
                @endforeach
            </colgroup>
            <tr>
                <th class="label" style="width: 24mm"></th>
                @foreach ($legendCodes as $code)
                    <th style="width: 7mm">{{ $code }}</th>
                @endforeach
            </tr>
            <tr>
                <td class="label">{{ $t['legend_days'] }}</td>
                @foreach ($legendCodes as $code)
                    <td>{{ ($legendTotals[$code]['days'] ?? 0) > 0 ? $legendTotals[$code]['days'] : '' }}</td>
                @endforeach
            </tr>
            <tr>
                <td class="label">{{ $t['legend_hours'] }}</td>
                @foreach ($legendCodes as $code)
                    <td>
                        @if (($legendTotals[$code]['hours'] ?? 0) > 0)
                            {{ \App\Services\WorkTimeTimesheetPdfGenerator::formatHours((float) $legendTotals[$code]['hours']) }}
                        @endif
                    </td>
                @endforeach
            </tr>
        </table>
    </div>
</body>
</html>
