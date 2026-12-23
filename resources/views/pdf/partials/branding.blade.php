@php
    $brand = \App\Services\PdfBranding::data();
    $logoDataUri = $logoDataUri ?? $brand['logoDataUri'];
    $brandCompanyEmail = $brandCompanyEmail ?? $brand['brandCompanyEmail'];
    $brandCompanyWebsite = $brandCompanyWebsite ?? $brand['brandCompanyWebsite'];
@endphp
<style>
    @page { margin-bottom: 22mm; }
    .pdf-footer {
        position: fixed;
        left: 0;
        right: 0;
        bottom: -14mm;
        height: 14mm;
        font-family: Jost, sans-serif;
    }
    .pdf-footer-line {
        border-top: 1px solid #111111;
        margin: 0 0 4px;
    }
    .pdf-footer-table { width: 100%; border-collapse: collapse; }
    .pdf-footer-table td { border: none; vertical-align: middle; padding: 0; }
    .pdf-footer-logo img { max-height: 8mm; max-width: 28mm; }
    .pdf-footer-contact { text-align: right; font-size: 8px; color: #222222; line-height: 1.3; }
</style>
<div class="pdf-footer">
    <div class="pdf-footer-line"></div>
    <table class="pdf-footer-table">
        <tr>
            <td class="pdf-footer-logo">
                @if (! empty($logoDataUri))
                    <img src="{{ $logoDataUri }}" alt="Futura Textiles">
                @endif
            </td>
            <td class="pdf-footer-contact">
                @if ($brandCompanyWebsite !== '')
                    <div>{{ $brandCompanyWebsite }}</div>
                @endif
                @if ($brandCompanyEmail !== '')
                    <div>{{ $brandCompanyEmail }}</div>
                @endif
            </td>
        </tr>
    </table>
</div>
