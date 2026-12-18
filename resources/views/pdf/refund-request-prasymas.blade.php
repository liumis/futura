<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>{{ $t['title'] }}</title>
    <style>
        @page { margin: 48px 52px; }
        body {
            margin: 0;
            color: #1a1f2e;
            font-family: DejaVu Sans, sans-serif;
            font-size: 12px;
            line-height: 1.55;
        }
        .place-date {
            text-align: right;
            color: #475569;
            margin-bottom: 36px;
        }
        .company {
            margin-bottom: 8px;
            color: #334155;
        }
        .company-name {
            font-weight: 700;
            color: #111111;
            font-size: 13px;
        }
        .recipient {
            margin: 28px 0 24px;
        }
        .recipient-label {
            color: #64748b;
            font-size: 11px;
            margin-bottom: 4px;
        }
        .title {
            text-align: center;
            font-size: 18px;
            font-weight: 700;
            letter-spacing: 0.06em;
            color: #111111;
            margin: 28px 0 28px;
            text-transform: uppercase;
        }
        .body-text {
            margin-bottom: 16px;
            text-align: justify;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin: 22px 0 28px;
        }
        .meta-table th,
        .meta-table td {
            border: 1px solid #cbd5e1;
            padding: 8px 10px;
            text-align: left;
            vertical-align: top;
        }
        .meta-table th {
            width: 36%;
            background: #f1f5f9;
            font-weight: 700;
            color: #334155;
        }
        .signatures {
            width: 100%;
            margin-top: 56px;
            border-collapse: collapse;
        }
        .signatures td {
            width: 50%;
            vertical-align: top;
            padding-right: 24px;
        }
        .sig-label {
            color: #64748b;
            font-size: 11px;
            margin-bottom: 28px;
        }
        .sig-line {
            border-top: 1px solid #94a3b8;
            padding-top: 6px;
            color: #334155;
        }
    </style>
</head>
<body>
    <div class="place-date">{{ $t['place'] }}, {{ $documentDate }}</div>

    <div class="company">
        <div class="company-name">{{ $companyName }}</div>
        @if (filled($companyAddress))
            <div>{{ $companyAddress }}</div>
        @endif
        @if (filled($companyId) || filled($companyVat))
            <div>
                @if (filled($companyId)){{ $t['company_id_label'] }} {{ $companyId }}@endif
                @if (filled($companyId) && filled($companyVat)) · @endif
                @if (filled($companyVat)){{ $t['vat_label'] }} {{ $companyVat }}@endif
            </div>
        @endif
        @if (filled($companyEmail))
            <div>{{ $companyEmail }}</div>
        @endif
    </div>

    <div class="recipient">
        <div class="recipient-label">{{ $t['recipient_label'] }}</div>
        <div class="company-name">{{ $counterpartName }}</div>
        @if (filled($counterpartContact))
            <div>{{ $counterpartContact }}</div>
        @endif
    </div>

    <div class="title">{{ $titleLt }}<br><span style="font-size:14px;letter-spacing:0.04em;">{{ $titleEn }}</span></div>

    <p class="body-text">{!! nl2br(e($bodyLt)) !!}</p>
    <p class="body-text">{!! nl2br(e($bodyEn)) !!}</p>

    <table class="meta-table">
        <tr>
            <th>{{ $t['amount'] }}</th>
            <td>{{ $amountFormatted }}</td>
        </tr>
        <tr>
            <th>{{ $t['invoice'] }}</th>
            <td>{{ $invoiceReference }}</td>
        </tr>
        <tr>
            <th>{{ $t['counterpart'] }}</th>
            <td>{{ $counterpartName }}</td>
        </tr>
        <tr>
            <th>{{ $t['date'] }}</th>
            <td>{{ $documentDate }}</td>
        </tr>
        <tr>
            <th>{{ $t['reason'] }}</th>
            <td>{{ $reason }}</td>
        </tr>
        @if (filled($bankReference))
            <tr>
                <th>{{ $t['bank_ref'] }}</th>
                <td>{{ $bankReference }}</td>
            </tr>
        @endif
    </table>

    <p class="body-text">
        {{ $closingLt }}
        {{ $closingEn }}
    </p>

    <table class="signatures">
        <tr>
            <td>
                <div class="sig-label">{{ $t['sig_prepared'] }}</div>
                <div class="sig-line">{{ $preparedBy }}</div>
            </td>
            <td>
                <div class="sig-label">{{ $t['date'] }}</div>
                <div class="sig-line">{{ $documentDate }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
