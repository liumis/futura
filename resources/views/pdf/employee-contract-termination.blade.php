<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $t['title'] }}</title>
    <style>
        @page { margin: 36px 40px; }
        body {
            margin: 0;
            color: #1a1f2e;
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            line-height: 1.5;
        }
        .title {
            font-size: 18px;
            font-weight: 700;
            color: #111111;
            margin: 0 0 6px;
        }
        .meta { color: #64748b; margin-bottom: 18px; }
        .section { margin-bottom: 16px; }
        .section-title {
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #111111;
            border-bottom: 1px solid #cbd5e1;
            padding-bottom: 4px;
            margin-bottom: 8px;
        }
        table { width: 100%; border-collapse: collapse; }
        th, td {
            border: 1px solid #cbd5e1;
            padding: 6px 8px;
            text-align: left;
            vertical-align: top;
        }
        th {
            width: 34%;
            background: #f1f5f9;
            font-weight: 700;
        }
        .reason {
            white-space: pre-wrap;
        }
        .footer {
            margin-top: 28px;
            color: #64748b;
            font-size: 10px;
        }
    </style>
</head>
<body>
    <p class="title">{{ $t['title'] }}</p>
    <p class="meta">
        {{ $t['generated'] }} {{ now()->format('Y-m-d H:i:s') }}
        · {{ $t['contract'] }} #{{ $contract->getKey() }}
    </p>

    <div class="section">
        <div class="section-title">{{ $t['employer'] }}</div>
        <div>{{ $company->company_name ?: $t['company_fallback'] }}</div>
        @if (filled($company->company_id))
            <div>{{ $t['company_id'] }}: {{ $company->company_id }}</div>
        @endif
        @if (filled($company->company_address))
            <div>{{ $company->company_address }}</div>
        @endif
        @if (filled($company->company_email))
            <div>{{ $company->company_email }}</div>
        @endif
    </div>

    <div class="section">
        <div class="section-title">{{ $t['employee'] }}</div>
        <table>
            <tr>
                <th>{{ $t['full_name'] }}</th>
                <td>{{ $employee?->fullName() ?? '—' }}</td>
            </tr>
            <tr>
                <th>{{ $t['position'] }}</th>
                <td>{{ $employeePosition ?: '—' }}</td>
            </tr>
            <tr>
                <th>{{ $t['personal_email'] }}</th>
                <td>{{ $employee?->email ?: '—' }}</td>
            </tr>
            <tr>
                <th>{{ $t['phone'] }}</th>
                <td>{{ $employee?->phone ?: '—' }}</td>
            </tr>
            <tr>
                <th>{{ $t['address'] }}</th>
                <td>{{ $employee?->address ?: '—' }}</td>
            </tr>
        </table>
    </div>

    <div class="section">
        <div class="section-title">{{ $t['terminated_contract'] }}</div>
        <table>
            <tr>
                <th>{{ $t['sign_date'] }}</th>
                <td>{{ optional($contract->sign_date)->format('Y-m-d') ?? '—' }}</td>
            </tr>
            <tr>
                <th>{{ $t['effective_from'] }}</th>
                <td>{{ optional($contract->effective_date_from)->format('Y-m-d') ?? '—' }}</td>
            </tr>
            <tr>
                <th>{{ $t['valid_to_previous'] }}</th>
                <td>{{ optional($contract->valid_to)->format('Y-m-d') ?? $t['open_ended'] }}</td>
            </tr>
            <tr>
                <th>{{ $t['termination_date'] }}</th>
                <td>{{ optional($contract->termination_date)->format('Y-m-d') ?? '—' }}</td>
            </tr>
            <tr>
                <th>{{ $t['unused_leave'] }}</th>
                <td>
                    @if ($contract->unused_annual_leave_days === null)
                        —
                    @else
                        {{ number_format((float) $contract->unused_annual_leave_days, 2, '.', '') }}
                        ({{ $t['accrued'] }} {{ number_format((float) $contract->annual_leave_accrued_days, 2, '.', '') }},
                        {{ $t['used'] }} {{ number_format((float) $contract->annual_leave_used_days, 2, '.', '') }})
                    @endif
                </td>
            </tr>
            <tr>
                <th>{{ $t['reason'] }}</th>
                <td class="reason">{{ $contract->termination_reason ?: '—' }}</td>
            </tr>
        </table>
    </div>

    <p class="footer">
        {{ $t['footer'] }}
    </p>
</body>
</html>
