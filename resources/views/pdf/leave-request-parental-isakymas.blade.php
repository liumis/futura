<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>Įsakymas / Order</title>
    <style>
        @page { margin: 32mm 22mm 22mm 22mm; }
        body {
            margin: 0;
            color: #111111;
            font-family: DejaVu Serif, DejaVu Sans, serif;
            font-size: 12px;
            line-height: 1.45;
        }
        .company {
            text-align: center;
            margin: 0 0 22px;
        }
        .company-name {
            font-weight: 700;
            font-size: 13px;
            letter-spacing: 0.02em;
        }
        .company-line {
            font-style: italic;
            font-size: 11px;
            margin-top: 2px;
        }
        .heading,
        .title,
        .subject,
        .date-line,
        .place {
            text-align: center;
        }
        .heading {
            font-weight: 700;
            font-size: 14px;
            letter-spacing: 0.06em;
            margin: 0;
        }
        .title {
            font-weight: 700;
            font-style: italic;
            font-size: 16px;
            letter-spacing: 0.08em;
            margin: 10px 0 0;
        }
        .subject {
            font-weight: 700;
            font-size: 12px;
            margin: 8px 0 0;
        }
        .en {
            margin-top: 14px;
        }
        .date-line {
            margin-top: 16px;
            font-weight: 700;
        }
        .place {
            margin-top: 2px;
        }
        .body-text {
            margin: 28px 0 0;
            text-align: justify;
        }
        .body-text-en {
            margin: 14px 0 0;
            text-align: justify;
        }
        .signatures {
            width: 100%;
            margin-top: 64px;
            border-collapse: collapse;
        }
        .signatures td {
            width: 50%;
            vertical-align: top;
            font-weight: 700;
        }
        .signatures td.name {
            text-align: right;
        }
        .sig-en {
            font-weight: 400;
            font-size: 11px;
        }
        body.compact .company { margin-bottom: 12px; }
        body.compact .en { margin-top: 8px; }
        body.compact .date-line { margin-top: 10px; }
        body.compact .body-text { margin-top: 12px; }
        body.compact .body-text + .body-text { margin-top: 8px; }
        body.compact .body-text-en { margin-top: 8px; }
        body.compact .signatures { margin-top: 28px; }
    </style>
</head>
<body class="{{ ! empty($compact) ? 'compact' : '' }}">
    <div class="company">
        <div class="company-name">{{ $companyName }}</div>
        @if (filled($companyLineLt))
            <div class="company-line">{{ $companyLineLt }}</div>
        @endif
        @if (filled($companyLineEn))
            <div class="company-line">{{ $companyLineEn }}</div>
        @endif
    </div>

    <div class="heading">{{ $headingLt }}</div>
    <div class="title">{{ $titleLt }}</div>
    <div class="subject">{{ $subjectLt }}</div>

    <div class="en">
        <div class="heading">{{ $headingEn }}</div>
        <div class="title">{{ $titleEn }}</div>
        <div class="subject">{{ $subjectEn }}</div>
    </div>

    <div class="date-line">{{ $dateLineLt }}</div>
    <div class="date-line">{{ $dateLineEn }}</div>
    <div class="place">{{ $place }}</div>

    @foreach (($paragraphsLt ?? (filled($bodyLt ?? null) ? [$bodyLt] : [])) as $paragraph)
        <p class="body-text">{{ $paragraph }}</p>
    @endforeach
    @if (filled($paymentLt ?? null))
        <p class="body-text">{{ $paymentLt }}</p>
    @endif

    @foreach (($paragraphsEn ?? (filled($bodyEn ?? null) ? [$bodyEn] : [])) as $paragraph)
        <p class="body-text-en">{{ $paragraph }}</p>
    @endforeach
    @if (filled($paymentEn ?? null))
        <p class="body-text-en">{{ $paymentEn }}</p>
    @endif

    <table class="signatures">
        <tr>
            <td>
                {{ $directorTitleLt }}
                <div class="sig-en">{{ $directorTitleEn }}</div>
            </td>
            <td class="name">{{ $directorName }}</td>
        </tr>
    </table>
</body>
</html>
