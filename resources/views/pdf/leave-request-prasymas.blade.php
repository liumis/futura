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
        .director-title {
            margin-top: 10px;
        }
        .director-name {
            font-weight: 700;
        }
        .addressee {
            text-align: center;
            margin: 28px 0 18px;
            font-size: 13px;
        }
        .title {
            text-align: center;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            margin: 0 0 6px;
            line-height: 1.35;
        }
        .title-en {
            display: block;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.03em;
            margin-top: 2px;
            text-transform: uppercase;
            color: #222222;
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
            margin: 0 0 18px;
            color: #222222;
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
        .footer {
            margin-top: 48px;
            font-size: 9px;
            color: #94a3b8;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="company-name">{{ $companyName }}</div>
        <div class="director-title">{{ $directorTitle }}</div>
        <div class="director-name">{{ $directorName }}</div>
    </div>

    <div class="addressee">{{ $addressee }}</div>

    <div class="title">
        PRAŠYMAS
        <span class="title-en">REQUEST</span>
    </div>
    <div class="title" style="margin-top: 10px;">
        {{ $titleLt }}
        <span class="title-en">{{ $titleEn }}</span>
    </div>

    <div class="doc-date">
        <div class="doc-date-value">{{ $documentDate }}</div>
        <div class="doc-date-label">(data / date)</div>
    </div>

    <p class="body-text">{{ $bodyLt }}</p>
    <p class="body-text-en">{{ $bodyEn }}</p>

    @if (! empty($showPayment) && filled($paymentLt))
        <p class="body-text">{{ $paymentLt }}</p>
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

    <div class="footer">
        {{ $t['footer'] }} · Leave request #{{ $leaveRequestId }}
    </div>
</body>
</html>
