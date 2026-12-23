<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <title>Įsakymas / Order</title>
    <style>
        @page { margin: 32mm 22mm 22mm 22mm;  margin-bottom: 22mm; }
        body {
            margin: 0;
            color: #111111;
            font-family: Jost, sans-serif;
            font-size: 12px;
            line-height: 1.45;
        }
        .company-identity,
        .company {
            text-align: center;
            margin: 0 0 14px;
        }
        .pdf-brand { margin-bottom: 8px; }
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
            font-size: 16px;
            letter-spacing: 0.08em;
            margin: 10px 0 0;
        }
        .subject {
            font-weight: 700;
            font-size: 12px;
            margin: 8px 0 0;
        }
        .subject-en {
            margin-top: 2px;
            font-weight: 700;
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
        body.compact .pdf-brand { margin-bottom: 4px; }
        body.compact .company { margin-bottom: 6px; }
        body.compact .title { margin-top: 4px; }
        body.compact .date-line { margin-top: 8px; }
        body.compact .body-text { margin-top: 8px; }
        body.compact .body-text-en { margin-top: 4px; }
        body.compact .signatures { margin-top: 16px; }
    </style>
    @include('pdf.partials.fonts')
</head>
<body class="{{ ! empty($compact) ? 'compact' : '' }}">
    @include('pdf.partials.company-identity')
    

    <div class="heading">{{ $headingLt }} / {{ $headingEn }}</div>
    <div class="title">{{ $titleLt }} / {{ $titleEn }}</div>
    <div class="subject">{{ $subjectLt }}</div>
    <div class="subject subject-en">{{ $subjectEn }}</div>

    <div class="date-line">{{ $dateLineLt }} Nr. / No. {{ $orderNumber }}</div>
    <div class="place">{{ $place }}</div>

    @php
        $orderParagraphsLt = $paragraphsLt ?? (filled($bodyLt ?? null) ? [$bodyLt] : []);
        $orderParagraphsEn = $paragraphsEn ?? (filled($bodyEn ?? null) ? [$bodyEn] : []);
    @endphp
    @foreach ($orderParagraphsLt as $index => $paragraph)
        <p class="body-text">{{ $paragraph }}</p>
        @if (filled($orderParagraphsEn[$index] ?? null))
            <p class="body-text-en">{{ $orderParagraphsEn[$index] }}</p>
        @endif
    @endforeach
    @if (filled($paymentLt ?? null))
        <p class="body-text">{{ $paymentLt }}</p>
    @endif
    @if (filled($paymentEn ?? null))
        <p class="body-text-en">{{ $paymentEn }}</p>
    @endif

    <table class="signatures">
        <tr>
            <td>
                {{ $directorTitleLt }} / {{ $directorTitleEn }}
            </td>
            <td class="name">{{ $directorName }}</td>
        </tr>
    </table>
    @include('pdf.partials.branding')
</body>
</html>
