<!DOCTYPE html>
<html lang="lt">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 0; }
        body {
            margin: 0;
            font-family: Jost, sans-serif;
            color: #2d2d2d;
        }
        .signature-stamp {
            border: 0.6pt solid #aaa;
            padding: 4px 6px;
            width: 100%;
            box-sizing: border-box;
            font-size: 7px;
            line-height: 1.25;
        }
        .label {
            font-weight: bold;
            font-size: 6.5px;
            margin-bottom: 2px;
        }
        .name {
            font-weight: bold;
            font-size: 10px;
            margin: 2px 0;
        }
        .meta {
            font-size: 7px;
            margin-top: 1px;
        }
    </style>
    @include('pdf.partials.fonts')
</head>
<body>
    <div class="signature-stamp">
        <div class="label">{{ $stampTitle }}</div>
        <div class="name">{{ $approverName }}</div>
        <div class="meta">{{ $timestampLabel }}</div>
        <div class="meta">{{ $purposeLabel }}</div>
    </div>
</body>
</html>
