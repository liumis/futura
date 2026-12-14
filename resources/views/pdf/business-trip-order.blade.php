<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>{{ $t['title'] }} {{ $orderNumber }}</title>
    <style>
        @page { margin: 36px 40px; }
        body {
            margin: 0;
            color: #1a1f2e;
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            line-height: 1.45;
        }
        .company { font-weight: 700; font-size: 13px; }
        .muted { color: #475569; }
        .right { text-align: right; }
        .title {
            text-align: center;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.12em;
            margin: 18px 0 4px;
        }
        .subtitle { text-align: center; font-weight: 700; margin-bottom: 4px; }
        .doc-no { text-align: center; margin-bottom: 16px; }
        .status {
            text-align: center;
            font-size: 10px;
            color: #475569;
            margin-bottom: 14px;
        }
        table.meta, table.grid, table.sign {
            width: 100%;
            border-collapse: collapse;
            margin: 10px 0 14px;
        }
        table.meta th, table.meta td, table.grid th, table.grid td {
            border: 1px solid #cbd5e1;
            padding: 6px 8px;
            vertical-align: top;
            text-align: left;
        }
        table.meta th, table.grid th {
            width: 32%;
            background: #f1f5f9;
            font-weight: 700;
        }
        table.grid th { width: auto; }
        .section { font-weight: 700; margin: 12px 0 4px; }
        table.sign td { width: 50%; vertical-align: top; padding-top: 28px; }
    </style>
</head>
<body>
    <div class="company">{{ $companyName }}</div>
    <div class="muted">
        {{ $t['company_code'] }}: {{ $companyId !== '' ? $companyId : '—' }}
        @if ($companyVat !== '')
            | {{ $t['vat'] }}: {{ $companyVat }}
        @endif
    </div>
    <div class="right muted">{{ $t['date'] }}: {{ $orderDate }}</div>

    <div class="title">{{ mb_strtoupper($t['title']) }}</div>
    <div class="subtitle">{{ $t['subtitle'] }}</div>
    <div class="doc-no">Nr. / No.: {{ $orderNumber }}</div>
    <div class="status">{{ $confirmed ? $t['confirmed'] : $t['not_confirmed'] }}</div>

    <div class="section">{{ $t['persons'] }}</div>
    <table class="meta">
        <tr>
            <th>{{ $t['person'] }}</th>
            <td>
                {{ $employeeName }}
                @if ($employeePosition !== '')
                    — {{ $employeePosition }}
                @endif
            </td>
        </tr>
        <tr>
            <th>{{ $t['purpose'] }}</th>
            <td>{{ $purpose !== '' ? $purpose : '—' }}</td>
        </tr>
        <tr>
            <th>{{ $t['destination'] }}</th>
            <td>{{ $country }}</td>
        </tr>
        <tr>
            <th>{{ $t['duration'] }}</th>
            <td>{{ $t['from'] }}: {{ $dateFrom }} · {{ $t['to'] }}: {{ $dateTo }} · {{ $t['days'] }}: {{ $calendarDays }}</td>
        </tr>
    </table>

    <div class="section">{{ $t['allowance'] }}</div>
    <table class="grid">
        <tr>
            <th>{{ $t['country'] }}</th>
            <th>{{ $t['rate'] }}</th>
            <th>{{ $t['units'] }}</th>
            <th>{{ $t['total'] }} (EUR)</th>
        </tr>
        <tr>
            <td>{{ $country }}</td>
            <td>{{ $dailyRate }}</td>
            <td>{{ $payableUnits }}</td>
            <td>{{ $amount }}</td>
        </tr>
        <tr>
            <th>{{ $t['employee'] }}</th>
            <td colspan="2">{{ $employeeName }}</td>
            <td>{{ $amount }}</td>
        </tr>
    </table>

    <div class="section">{{ $t['conditions'] }}</div>
    <div>{{ $conditions !== '' ? $conditions : $t['default_conditions'] }}</div>

    <p style="margin-top: 18px;">
        {{ $t['acknowledged'] }}: {{ $employeeName }}
        @if ($employeePosition !== '')
            — {{ $employeePosition }}
        @endif
    </p>

    <div class="section">{{ $t['signatures'] }}</div>
    <table class="sign">
        <tr>
            <td>{{ $t['director'] }}: {{ $approverName }}<br>{{ $t['signature'] }}: ______________</td>
            <td>{{ $t['date'] }}: ______________</td>
        </tr>
    </table>
</body>
</html>
