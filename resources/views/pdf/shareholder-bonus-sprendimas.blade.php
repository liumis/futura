<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>Akcininkų sprendimas / Shareholders' decision</title>
    <style>
        @page { margin: 48px 52px; }
        body {
            margin: 0;
            color: #1a1f2e;
            font-family: DejaVu Sans, sans-serif;
            font-size: 12px;
            line-height: 1.55;
        }
        .place-date { text-align: right; color: #475569; margin-bottom: 36px; }
        .company { margin-bottom: 28px; color: #334155; }
        .company-name { font-weight: 700; color: #111111; font-size: 13px; }
        .title {
            text-align: center;
            font-size: 20px;
            font-weight: 700;
            letter-spacing: 0.06em;
            color: #111111;
            margin: 28px 0 12px;
            text-transform: uppercase;
        }
        .doc-no { text-align: center; font-size: 12px; font-weight: 700; margin-bottom: 28px; color: #334155; }
        .body-text { margin-bottom: 18px; text-align: justify; }
        .meta-table { width: 100%; border-collapse: collapse; margin: 22px 0 28px; }
        .meta-table th, .meta-table td {
            border: 1px solid #cbd5e1;
            padding: 8px 10px;
            text-align: left;
            vertical-align: top;
        }
        .meta-table th { width: 36%; background: #f1f5f9; font-weight: 700; color: #334155; }
        .comment { margin-top: 8px; white-space: pre-wrap; }
        .signatures { width: 100%; margin-top: 56px; border-collapse: collapse; }
        .signatures td { width: 50%; vertical-align: top; padding-right: 24px; }
        .sig-label { color: #64748b; font-size: 11px; margin-bottom: 28px; }
        .sig-line { border-top: 1px solid #94a3b8; padding-top: 6px; color: #334155; min-height: 24px; }
        .note {
            margin-top: 24px;
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            font-size: 11px;
            color: #475569;
        }
        .footer { margin-top: 48px; font-size: 10px; color: #94a3b8; }
    </style>
</head>
<body>
    <div class="place-date">{{ $generatedAt }}</div>

    <div class="company">
        <div class="company-name">{{ $companyName }}</div>
        @if (filled($companyAddress))<div>{{ $companyAddress }}</div>@endif
        @if (filled($companyId))<div>{{ $t['company_code'] }}: {{ $companyId }}</div>@endif
    </div>

    <div class="title">Akcininkų sprendimas<br><span style="font-size:14px;letter-spacing:0.04em;">Shareholders' decision</span></div>
    <div class="doc-no">Nr. / No. {{ $decisionNumber }}</div>

    <p class="body-text">
        {{ $companyName }} akcininkai, vadovaudamiesi Lietuvos Respublikos įstatymais ir bendrovės steigimo dokumentais,
        <strong>NUSPRENDŽIA:</strong>
    </p>

    <p class="body-text">
        1. Patvirtinti generalinio direktoriaus / vadovo <strong>{{ $employeeName }}</strong>@if (filled($employeePosition)) ({{ $employeePosition }})@endif
        priedo (premijos) mokėjimą <strong>{{ $bonusAmount }}</strong> už {{ $periodLabel }}.
    </p>

    <p class="body-text">
        2. Įpareigoti generalinį direktorių / vadovą užtikrinti, kad priedas būtų apskaičiuotas, apmokestintas ir išmokėtas
        pagal galiojančius teisės aktus kartu su {{ $periodLabel }} darbo užmokesčiu arba {{ $paymentDate }}.
    </p>

    <p class="body-text">
        The shareholders of {{ $companyName }}, acting in accordance with the laws of the Republic of Lithuania and the company's constitutional documents,
        <strong>HEREBY RESOLVE:</strong>
    </p>

    <p class="body-text">
        1. To approve the payment of a bonus of <strong>{{ $bonusAmount }}</strong> to the general manager / head
        <strong>{{ $employeeName }}</strong>@if (filled($employeePosition)) ({{ $employeePosition }})@endif for {{ $periodLabelEn }}.
    </p>

    <p class="body-text">
        2. To instruct the general manager / head to ensure that the bonus is calculated, taxed and paid
        in accordance with applicable law together with the {{ $periodLabelEn }} salary or on {{ $paymentDate }}.
    </p>

    <table class="meta-table">
        <tr><th>Asmuo / Person</th><td>{{ $employeeName }}</td></tr>
        <tr><th>Laikotarpis / Period</th><td>{{ $periodLabel }}</td></tr>
        <tr><th>Priedo suma (bruto) / Bonus amount (gross)</th><td>{{ $bonusAmount }}</td></tr>
        <tr><th>Mokėjimo data / Payment date</th><td>{{ $paymentDate }}</td></tr>
        @if (filled($comment))
            <tr><th>Pastaba / Note</th><td><div class="comment">{{ $comment }}</div></td></tr>
        @endif
    </table>

    <div class="note">
        Šis dokumentas pasirašomas akcininkų posėdyje / sprendimo procedūroje už sistemos ribų. Sistemoje saugoma
        projekto versija be vidinio patvirtinimo.<br>
        This document is signed at the shareholders' meeting / decision procedure outside the system. The system stores
        a draft version without internal approval.
    </div>

    <table class="signatures">
        <tr>
            <td>
                <div class="sig-label">Akcininkas / Shareholder</div>
                <div class="sig-line">&nbsp;</div>
            </td>
            <td>
                <div class="sig-label">Akcininkas / Shareholder</div>
                <div class="sig-line">&nbsp;</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        {{ $t['footer'] }} · Monthly payment #{{ $paymentId }}
    </div>
</body>
</html>
