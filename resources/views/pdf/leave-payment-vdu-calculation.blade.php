<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>VDU skaičiavimas / Average wage calculation</title>
    <style>
        @page { margin: 42px 48px; }
        body {
            margin: 0;
            color: #1a1f2e;
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            line-height: 1.45;
        }
        .header { margin-bottom: 18px; }
        .company-name { font-weight: 700; font-size: 13px; }
        .title {
            text-align: center;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            margin: 18px 0 4px;
        }
        .title-en {
            display: block;
            font-size: 11px;
            margin-top: 2px;
            letter-spacing: 0.03em;
        }
        .meta {
            width: 100%;
            border-collapse: collapse;
            margin: 16px 0;
        }
        .meta th, .meta td {
            border: 1px solid #cbd5e1;
            padding: 6px 8px;
            text-align: left;
            vertical-align: top;
        }
        .meta th {
            width: 38%;
            background: #f1f5f9;
            font-weight: 700;
            color: #334155;
        }
        .section {
            font-weight: 700;
            margin: 18px 0 8px;
            font-size: 12px;
        }
        .data {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }
        .data th, .data td {
            border: 1px solid #cbd5e1;
            padding: 5px 6px;
            text-align: right;
            vertical-align: top;
        }
        .data th {
            background: #f8fafc;
            font-weight: 700;
            text-align: left;
        }
        .data td.left, .data th.left { text-align: left; }
        .note {
            margin-top: 14px;
            color: #475569;
            font-size: 10px;
        }
        .result {
            margin-top: 16px;
            padding: 10px 12px;
            background: #f0fdf4;
            border: 1px solid #86efac;
            font-size: 12px;
        }
        .footer {
            margin-top: 28px;
            font-size: 9px;
            color: #94a3b8;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $companyName }}</div>
        @if (filled($companyId))
            <div>{{ $t['company_code'] }}: {{ $companyId }}</div>
        @endif
    </div>

    <div class="title">
        Atostoginių / VDU skaičiavimas
        <span class="title-en">Leave pay / average wage (VDU) calculation</span>
    </div>

    <table class="meta">
        <tr>
            <th>Darbuotojas / Employee</th>
            <td>{{ $employeeName }}</td>
        </tr>
        <tr>
            <th>Prašymo tipas / Leave type</th>
            <td>{{ $leaveTypeName }}</td>
        </tr>
        <tr>
            <th>Atostogų laikotarpis / Leave period</th>
            <td>{{ $leaveFrom }} – {{ $leaveTo }} ({{ $leaveWorkingDays }} {{ $t['working_days'] }})</td>
        </tr>
        <tr>
            <th>VDU periodas / VDU base period</th>
            <td>{{ $periodFrom }} – {{ $periodTo }}</td>
        </tr>
        <tr>
            <th>Šaltinis / Source</th>
            <td>{{ $sourceLabel }}</td>
        </tr>
    </table>

    <div class="section">1. Mėnesių suvestinė / Monthly summary</div>
    <table class="data">
        <thead>
            <tr>
                <th class="left">Mėnuo / Month</th>
                <th>Bruto (raw)</th>
                <th>Išskirta / Excluded</th>
                <th>Įskaitoma / Includable</th>
                <th>Dirbta d. / Worked</th>
                <th>Neįskaitoma d. / Excluded d.</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($months as $month)
                <tr>
                    <td class="left">{{ $month['label'] }}</td>
                    <td>{{ number_format((float) $month['gross_raw'], 2, '.', '') }}</td>
                    <td>{{ number_format((float) $month['excluded_pay'], 2, '.', '') }}</td>
                    <td>{{ number_format((float) $month['includable_pay'], 2, '.', '') }}</td>
                    <td>{{ number_format((float) $month['worked_days'], 2, '.', '') }}</td>
                    <td>{{ number_format((float) $month['excluded_days'], 2, '.', '') }}</td>
                </tr>
            @empty
                <tr>
                    <td class="left" colspan="6">{{ $t['no_months'] }}</td>
                </tr>
            @endforelse
            <tr>
                <th class="left">Iš viso / Total</th>
                <th>{{ number_format((float) $periodEarningsRaw, 2, '.', '') }}</th>
                <th>{{ number_format((float) $periodExcludedPay, 2, '.', '') }}</th>
                <th>{{ number_format((float) $periodEarnings, 2, '.', '') }}</th>
                <th>{{ number_format((float) $periodWorkedDays, 2, '.', '') }}</th>
                <th>{{ number_format((float) $periodExcludedDays, 2, '.', '') }}</th>
            </tr>
        </tbody>
    </table>

    <div class="section">2. Išskirti laikotarpiai / Excluded periods</div>
    <table class="data">
        <thead>
            <tr>
                <th class="left">Tipas / Type</th>
                <th class="left">Laikotarpis / Period</th>
                <th>Dienos / Days</th>
                <th>Suma / Amount €</th>
                <th class="left">Priežastis / Reason</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($exclusions as $row)
                <tr>
                    <td class="left">{{ $row['type'] }}</td>
                    <td class="left">{{ $row['date_from'] }} – {{ $row['date_to'] }}</td>
                    <td>{{ number_format((float) $row['days'], 2, '.', '') }}</td>
                    <td>{{ number_format((float) $row['amount'], 2, '.', '') }}</td>
                    <td class="left">{{ $row['reason'] }}</td>
                </tr>
            @empty
                <tr>
                    <td class="left" colspan="5">{{ $t['no_exclusions'] }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="result">
        <strong>VDU</strong> =
        {{ number_format((float) $periodEarnings, 2, '.', '') }} €
        ÷ {{ number_format((float) $periodWorkedDays, 2, '.', '') }} {{ $t['working_days'] }}
        = <strong>{{ number_format((float) $dailyVdu, 4, '.', '') }} €/{{ $t['day'] }}</strong>
        <br>
        <strong>{{ $t['payment'] }}</strong> =
        {{ number_format((float) $dailyVdu, 4, '.', '') }} × {{ $leaveWorkingDays }}
        = <strong>{{ number_format((float) $gross, 2, '.', '') }} €</strong>
    </div>

    <p class="note">
        {{ $t['rule_note'] }}
    </p>

    <div class="footer">
        {{ $t['footer'] }} · Leave request #{{ $leaveRequestId }} · {{ $generatedAt }}
    </div>
</body>
</html>
