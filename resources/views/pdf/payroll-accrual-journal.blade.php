<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>{{ $t['title'] }}</title>
    <style>
        @page { margin: 5mm 5mm 5mm; size: A4 landscape; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: #111;
            font-family: DejaVu Sans, sans-serif;
            font-size: 6px;
            line-height: 1.15;
        }
        .branding { width: 100%; margin-bottom: 3px; table-layout: fixed; }
        .branding td { border: none; vertical-align: middle; padding: 0; }
        .branding .logo-cell { width: 28mm; }
        .branding .info-cell { text-align: center; }
        .branding .logo-cell img { max-height: 11mm; max-width: 26mm; }
        .company { font-size: 7px; font-weight: 700; margin: 0 0 1px; }
        .company-meta { font-size: 5.5px; color: #555; margin: 0; }
        .title {
            font-size: 9px;
            font-weight: 700;
            text-align: center;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            margin: 1px 0 2px;
        }
        .doc-no {
            text-align: center;
            font-size: 6.5px;
            font-weight: 700;
            margin-bottom: 2px;
        }
        .period-line {
            text-align: center;
            font-size: 6px;
            margin-bottom: 3px;
        }
        table.sheet {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        .sheet th, .sheet td {
            border: 0.35pt solid #222;
            vertical-align: middle;
            text-align: center;
            padding: 1px 1px;
            word-wrap: break-word;
        }
        .sheet th {
            font-size: 3.6px;
            font-weight: 700;
            background: #f3f4f6;
            line-height: 1.05;
        }
        .sheet thead th { padding: 2px 1px; }
        .sheet td.cell-text {
            font-size: 5px;
            text-align: left;
            vertical-align: middle;
            padding: 1px 2px;
        }
        .sheet td.cell-name { min-width: 18mm; }
        .sheet td.cell-num { font-size: 5px; }
        .sheet tr.totals td {
            font-weight: 700;
            background: #f9fafb;
        }
        .signatures {
            margin-top: 6px;
            width: 100%;
        }
        .signatures td {
            border: none;
            font-size: 6px;
            padding-top: 8px;
            width: 50%;
        }
    </style>
</head>
<body>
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
                        @if (filled($companyEmail) && filled($companyPhone)) · @endif
                        @if (filled($companyPhone)){{ $companyPhone }}@endif
                    </div>
                @endif
            </td>
            <td style="width: 24mm; text-align: right; font-size: 6px; vertical-align: bottom;">
                {{ $periodLabel }}
            </td>
        </tr>
    </table>

    <div class="title">{{ $t['title'] }}</div>
    <div class="doc-no">{{ $t['no_short'] }} {{ $documentNumber }}</div>
    <div class="period-line">{{ $periodLabel }}</div>

    <table class="sheet">
        <thead>
            <tr>
                <th rowspan="2">{{ $t['row_no'] }}</th>
                <th rowspan="2">{{ $t['worked_days'] }}</th>
                <th rowspan="2">{{ $t['worked_hours'] }}</th>
                <th rowspan="2">{{ $t['rest_holiday_hours'] }}</th>
                <th rowspan="2">{{ $t['absence_hours'] }}</th>
                <th rowspan="2">{{ $t['paper_salary'] }}</th>
                <th rowspan="2">{{ $t['npd'] }}</th>
                <th rowspan="2">{{ $t['name'] }}</th>
                <th rowspan="2">{{ $t['position'] }}</th>
                <th colspan="8">{{ $t['accruals'] }}</th>
                <th colspan="7">{{ $t['deductions'] }}</th>
                <th rowspan="2">{{ $t['net'] }}</th>
            </tr>
            <tr>
                <th>{{ $t['sick_pay'] }}</th>
                <th>{{ $t['accrued_work_days'] }}</th>
                <th>{{ $t['holiday_work'] }}</th>
                <th>{{ $t['bonus'] }}</th>
                <th>{{ $t['income_in_kind'] }}</th>
                <th>{{ $t['rest_days_avg'] }}</th>
                <th>{{ $t['vacation_comp'] }}</th>
                <th>{{ $t['total'] }}</th>
                <th>{{ $t['employer_vsd'] }}</th>
                <th>{{ $t['gpm'] }}</th>
                <th>{{ $t['vsd'] }}</th>
                <th>{{ $t['psd'] }}</th>
                <th>{{ $t['pillar'] }}</th>
                <th>{{ $t['income_in_kind_deduction'] }}</th>
                <th>{{ $t['total'] }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td class="cell-num">{{ $row['row_number'] }}</td>
                    <td class="cell-num">{{ $row['worked_days'] }}</td>
                    <td class="cell-num">{{ $row['worked_hours'] }}</td>
                    <td class="cell-num">{{ $row['rest_holiday_hours'] }}</td>
                    <td class="cell-num">{{ $row['absence_hours'] }}</td>
                    <td class="cell-num">{{ $row['paper_salary'] }}</td>
                    <td class="cell-num">{{ $row['npd'] }}</td>
                    <td class="cell-text cell-name">
                        <span>{{ $row['name'] }}</span><br>
                        <span>{{ $row['surname'] }}</span>
                    </td>
                    <td class="cell-text">{{ $row['position'] }}</td>
                    <td class="cell-num">{{ $row['sick_pay_company'] }}</td>
                    <td class="cell-num">{{ $row['accrued_work_days'] }}</td>
                    <td class="cell-num">{{ $row['holiday_work_pay'] }}</td>
                    <td class="cell-num">{{ $row['bonus'] }}</td>
                    <td class="cell-num">{{ $row['income_in_kind'] }}</td>
                    <td class="cell-num">{{ $row['rest_days_avg_pay'] }}</td>
                    <td class="cell-num">{{ $row['vacation_compensation'] }}</td>
                    <td class="cell-num">{{ $row['accruals_total'] }}</td>
                    <td class="cell-num">{{ $row['employer_vsd_249'] ?: $row['employer_vsd_177'] }}</td>
                    <td class="cell-num">{{ $row['gpm'] }}</td>
                    <td class="cell-num">{{ $row['vsd_employee'] }}</td>
                    <td class="cell-num">{{ $row['psd'] }}</td>
                    <td class="cell-num">{{ $row['second_pillar'] }}</td>
                    <td class="cell-num">{{ $row['income_in_kind_deduction'] }}</td>
                    <td class="cell-num">{{ $row['deductions_total'] }}</td>
                    <td class="cell-num">{{ $row['net'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="25">{{ $t['no_data'] }}</td>
                </tr>
            @endforelse
            @if (count($rows) > 0)
                <tr class="totals">
                    <td class="cell-num">{{ $t['total'] }}</td>
                    <td class="cell-num">{{ $totals['worked_days'] }}</td>
                    <td class="cell-num">{{ $totals['worked_hours'] }}</td>
                    <td class="cell-num"></td>
                    <td class="cell-num">{{ $totals['absence_hours'] }}</td>
                    <td class="cell-num">{{ $totals['paper_salary'] }}</td>
                    <td class="cell-num">{{ $totals['npd'] }}</td>
                    <td colspan="2"></td>
                    <td class="cell-num">{{ $totals['sick_pay_company'] }}</td>
                    <td class="cell-num">{{ $totals['accrued_work_days'] }}</td>
                    <td class="cell-num"></td>
                    <td class="cell-num">{{ $totals['bonus'] }}</td>
                    <td class="cell-num">{{ $totals['income_in_kind'] }}</td>
                    <td class="cell-num"></td>
                    <td class="cell-num"></td>
                    <td class="cell-num">{{ $totals['accruals_total'] }}</td>
                    <td class="cell-num">{{ $totals['employer_vsd_249'] ?: $totals['employer_vsd_177'] }}</td>
                    <td class="cell-num">{{ $totals['gpm'] }}</td>
                    <td class="cell-num">{{ $totals['vsd_employee'] }}</td>
                    <td class="cell-num">{{ $totals['psd'] }}</td>
                    <td class="cell-num">{{ $totals['second_pillar'] }}</td>
                    <td class="cell-num">{{ $totals['income_in_kind_deduction'] }}</td>
                    <td class="cell-num">{{ $totals['deductions_total'] }}</td>
                    <td class="cell-num">{{ $totals['net'] }}</td>
                </tr>
            @endif
        </tbody>
    </table>

    <table class="signatures">
        <tr>
            <td>{{ $t['director'] }}<br><br>_________________________</td>
            <td style="text-align: right;">{{ $t['chief_accountant'] }}<br><br>_________________________</td>
        </tr>
    </table>
</body>
</html>
