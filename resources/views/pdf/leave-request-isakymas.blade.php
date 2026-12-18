<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>Įsakymas</title>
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
            margin-bottom: 28px;
            color: #334155;
        }
        .company-name {
            font-weight: 700;
            color: #111111;
            font-size: 13px;
        }
        .title {
            text-align: center;
            font-size: 20px;
            font-weight: 700;
            letter-spacing: 0.08em;
            color: #111111;
            margin: 28px 0 12px;
            text-transform: uppercase;
        }
        .doc-no {
            text-align: center;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 28px;
            color: #334155;
        }
        .body-text {
            margin-bottom: 18px;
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
        .comment {
            margin-top: 8px;
            white-space: pre-wrap;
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
        .footer {
            margin-top: 48px;
            font-size: 10px;
            color: #94a3b8;
        }
    </style>
</head>
<body>
    <div class="place-date">
        {{ $generatedAt }}
    </div>

    <div class="company">
        <div class="company-name">{{ $companyName }}</div>
        @if (filled($companyAddress))
            <div>{{ $companyAddress }}</div>
        @endif
        @if (filled($companyId))
            <div>{{ $t['company_code'] }}: {{ $companyId }}</div>
        @endif
    </div>

    <div class="title">Įsakymas<br><span style="font-size:14px;letter-spacing:0.04em;">Order</span></div>
    <div class="doc-no">Nr. / No. {{ $orderNumber }}</div>

    <p class="body-text">
        Vadovaudamasis Lietuvos Respublikos darbo kodeksu ir įmonės vidaus tvarka,
        <strong>ĮSAKAU:</strong>
    </p>

    <p class="body-text">
        1. Suteikti darbuotojui <strong>{{ $employeeName }}</strong>@if (filled($employeePosition)) ({{ $employeePosition }})@endif
        <strong>{{ $leaveTypeName }}</strong>
        nuo <strong>{{ $dateFrom }}</strong> iki <strong>{{ $dateTo }}</strong> (imtinai).
    </p>

    <p class="body-text">
        2. Personalo / buhalterijos tarnybai užtikrinti šio įsakymo vykdymą.
    </p>

    <p class="body-text">
        In accordance with the Labour Code of the Republic of Lithuania and the company's internal rules,
        <strong>I HEREBY ORDER:</strong>
    </p>

    <p class="body-text">
        1. To grant employee <strong>{{ $employeeName }}</strong>@if (filled($employeePosition)) ({{ $employeePosition }})@endif
        <strong>{{ $leaveTypeName }}</strong>
        from <strong>{{ $dateFrom }}</strong> to <strong>{{ $dateTo }}</strong> (inclusive).
    </p>

    <p class="body-text">
        2. The HR / accounting department shall ensure the execution of this order.
    </p>

    <table class="meta-table">
        <tr>
            <th>Darbuotojas / Employee</th>
            <td>{{ $employeeName }}</td>
        </tr>
        <tr>
            <th>Atostogų / neatvykimo tipas / Leave / absence type</th>
            <td>{{ $leaveTypeName }}</td>
        </tr>
        <tr>
            <th>Laikotarpis / Period</th>
            <td>{{ $dateFrom }} – {{ $dateTo }}</td>
        </tr>
        @if (! empty($showPaymentTiming))
            <tr>
                <th>Atostoginių išmokėjimas / Leave pay</th>
                <td>{{ $paymentTimingLabel }}</td>
            </tr>
        @endif
        <tr>
            <th>Patvirtino / Approved by</th>
            <td>{{ $approverName }}</td>
        </tr>
        @if (filled($comment))
            <tr>
                <th>Pastaba / Note</th>
                <td><div class="comment">{{ $comment }}</div></td>
            </tr>
        @endif
    </table>

    <table class="signatures">
        <tr>
            <td>
                <div class="sig-label">Direktorius / įgaliotas asmuo / Director / authorised person</div>
                <div class="sig-line">{{ $approverName }}</div>
            </td>
            <td>
                <div class="sig-label">Data / Date</div>
                <div class="sig-line">{{ $generatedAt }}</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        {{ $t['footer'] }} · Leave request #{{ $leaveRequestId }} · Prašymas / Request #{{ $prasymasDocumentId ?? '—' }}
    </div>
</body>
</html>
