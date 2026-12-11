<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 22px 20px 28px; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: #1a1f2e;
            font-family: DejaVu Sans, sans-serif;
            font-size: 8.5px;
            line-height: 1.35;
        }
        .header {
            width: 100%;
            border-bottom: 2px solid #111111;
            padding-bottom: 8px;
            margin-bottom: 10px;
        }
        .title {
            font-size: 16px;
            font-weight: 700;
            color: #111111;
            margin: 0 0 2px;
        }
        .subtitle { font-size: 10px; color: #64748b; margin: 0 0 4px; }
        .meta { color: #64748b; font-size: 8px; }
        .company { margin-bottom: 10px; }
        .company-name { font-size: 10px; font-weight: 700; }
        h2 {
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #111111;
            margin: 12px 0 6px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border: 1px solid #cbd5e1;
            padding: 3px 4px;
            text-align: left;
            vertical-align: top;
        }
        th {
            background: #f1f5f9;
            font-size: 7.5px;
            text-transform: uppercase;
        }
        .right { text-align: right; }
        .totals td { font-weight: 700; background: #f8fafc; }
        .empty { text-align: center; color: #64748b; padding: 12px 6px; }
        .footer { margin-top: 12px; color: #64748b; font-size: 7.5px; }
    </style>
</head>
<body>
    <div class="header">
        <p class="title">{{ $title }}</p>
        <p class="subtitle">{{ $subtitle }}</p>
        <p class="meta">{{ $periodLabel }} · {{ $companyLabel }} · {{ $directionLabel }}</p>
    </div>

    <div class="company">
        <div class="company-name">{{ $company->company_name ?: $t['company'] }}</div>
        @if (filled($company->company_id))
            <div>{{ $t['company_id'] }}: {{ $company->company_id }}</div>
        @endif
    </div>

    <h2>{{ $t['summary'] }}</h2>
    <table>
        <thead>
            <tr>
                <th>{{ $t['rate'] }}</th>
                <th class="right">{{ $t['sales_net'] }}</th>
                <th class="right">{{ $t['output_vat'] }}</th>
                <th class="right">{{ $t['purchase_net'] }}</th>
                <th class="right">{{ $t['input_vat'] }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($groups as $group)
                <tr>
                    <td>{{ $group['rate_label'] }}</td>
                    <td class="right">{{ $group['sales_base_label'] }}</td>
                    <td class="right">{{ $group['output_vat_label'] }}</td>
                    <td class="right">{{ $group['purchase_base_label'] }}</td>
                    <td class="right">{{ $group['input_vat_label'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="empty">{{ $t['empty_summary'] }}</td>
                </tr>
            @endforelse
            @if ($groups->isNotEmpty())
                <tr class="totals">
                    <td class="right">{{ $t['total'] }}</td>
                    <td class="right">{{ $salesBaseLabel }}</td>
                    <td class="right">{{ $outputVatLabel }}</td>
                    <td class="right">{{ $purchaseBaseLabel }}</td>
                    <td class="right">{{ $inputVatLabel }}</td>
                </tr>
            @endif
        </tbody>
    </table>

    <p>
        <strong>{{ $isPayable ? $t['payable'] : $t['refundable'] }}:</strong>
        {{ $payableLabel }}
        {{ $t['formula'] }}
        @if ($unclassifiedVat > 0.004)
            · {{ $t['unclassified'] }} {{ $unclassifiedVatLabel }} {{ $t['unclassified_note'] }}
        @endif
    </p>

    <h2>{{ $t['invoices'] }}</h2>
    <table>
        <thead>
            <tr>
                <th>{{ $t['date'] }}</th>
                <th>{{ $t['invoice_no'] }}</th>
                <th>{{ $t['company'] }}</th>
                <th>{{ $t['type'] }}</th>
                <th>{{ $t['rate'] }}</th>
                <th class="right">{{ $t['net'] }}</th>
                <th class="right">{{ $t['vat'] }}</th>
                <th class="right">{{ $t['total'] }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($lines as $line)
                <tr>
                    <td>{{ $line['date'] }}</td>
                    <td>{{ $line['invoice_number'] }}</td>
                    <td>{{ $line['company'] }}</td>
                    <td>{{ $line['direction'] }}</td>
                    <td>{{ $line['rate'] }}</td>
                    <td class="right">{{ $line['base'] }}</td>
                    <td class="right">{{ $line['vat'] }}</td>
                    <td class="right">{{ $line['total'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="empty">{{ $t['empty_invoices'] }}</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">
        {{ $t['generated'] }} {{ $generatedAt }}
        · {{ $t['note_sales'] }}
        · {{ $t['note_purchase'] }}
    </div>
</body>
</html>
