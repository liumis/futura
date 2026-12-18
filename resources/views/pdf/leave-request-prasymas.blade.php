<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>Prašymas / Request</title>
    <style>
        @page { margin: 56px 64px; }
        body {
            margin: 0;
            color: #111111;
            font-family: DejaVu Sans, sans-serif;
            font-size: 12px;
            line-height: 1.55;
        }
        .header {
            margin-bottom: 28px;
        }
        .company-name {
            font-weight: 700;
            font-size: 13px;
            margin-bottom: 2px;
        }
        .applicant-title {
            margin-top: 10px;
        }
        .applicant-name {
            font-weight: 700;
        }
        .addressee {
            text-align: center;
            margin: 28px 0 4px;
            font-size: 13px;
        }
        .addressee-en {
            text-align: center;
            margin: 0 0 18px;
            font-size: 12px;
            color: #222222;
        }
        .title {
            text-align: center;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            margin: 0 0 4px;
            line-height: 1.35;
        }
        .title-block-en {
            text-align: center;
            margin: 14px 0 0;
        }
        .title-en {
            display: block;
            font-size: 14px;
            font-weight: 700;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            color: #222222;
            margin: 0 0 2px;
        }
        .doc-date {
            text-align: center;
            margin: 28px 0 36px;
        }
        .doc-date-value {
            font-weight: 700;
            letter-spacing: 0.02em;
        }
        .doc-date-label {
            margin-top: 2px;
            font-size: 11px;
            color: #444444;
        }
        .body-text {
            text-align: justify;
            text-indent: 36px;
            margin: 0 0 14px;
        }
        .body-text-en {
            text-align: justify;
            text-indent: 36px;
            margin: 0 0 14px;
            color: #222222;
        }
        .lang-gap {
            margin-top: 18px;
        }
        .comment {
            margin: 18px 0 0;
            text-align: justify;
            white-space: pre-wrap;
        }
        .signatures {
            width: 100%;
            margin-top: 64px;
            border-collapse: collapse;
        }
        .signatures td {
            width: 55%;
            vertical-align: bottom;
            text-align: center;
        }
        .signatures td.spacer {
            width: 45%;
        }
        .sig-name {
            font-weight: 700;
            margin-bottom: 18px;
        }
        .sig-lines {
            width: 100%;
            border-collapse: collapse;
        }
        .sig-lines td {
            width: 50%;
            vertical-align: top;
            text-align: center;
            padding: 0 8px;
        }
        .sig-line {
            border-top: 1px solid #111111;
            margin-top: 28px;
            padding-top: 4px;
            font-size: 10px;
            color: #444444;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $companyName }}</div>
        @if (filled($employeePosition))
            <div class="applicant-title">{{ $employeePosition }}</div>
        @endif
        <div class="applicant-name">{{ $employeeName }}</div>
    </div>

    <div class="addressee">{{ $addresseeLt }}</div>
    <div class="addressee-en">{{ $addresseeEn }}</div>

    <div class="title">PRAŠYMAS</div>
    <div class="title">{{ $titleLt }}</div>

    <div class="title-block-en">
        <span class="title-en">REQUEST</span>
        <span class="title-en">{{ $titleEn }}</span>
    </div>

    <div class="doc-date">
        <div class="doc-date-value">{{ $documentDate }}</div>
        <div class="doc-date-label">(data / date)</div>
    </div>

    {{-- Full Lithuanian text first --}}
    <p class="body-text">{{ $bodyLt }}</p>
    @if (! empty($showPayment) && filled($paymentLt))
        <p class="body-text">{{ $paymentLt }}</p>
    @endif

    {{-- Then full English text --}}
    <p class="body-text-en lang-gap">{{ $bodyEn }}</p>
    @if (! empty($showPayment) && filled($paymentEn))
        <p class="body-text-en">{{ $paymentEn }}</p>
    @endif

    @if (filled($comment))
        <div class="comment">
            <strong>Komentaras / Comment:</strong><br>
            {{ $comment }}
        </div>
    @endif

    <table class="signatures">
        <tr>
            <td class="spacer"></td>
            <td>
                <div class="sig-name">{{ $employeeName }}</div>
                <table class="sig-lines">
                    <tr>
                        <td>
                            <div class="sig-line">(parašas / signature)</div>
                        </td>
                        <td>
                            <div class="sig-line">(vardas, pavardė / full name)</div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
