@php
    $brand = \App\Services\PdfBranding::data();
    $logoDataUri = $logoDataUri ?? $brand['logoDataUri'];
    $brandCompanyName = $brandCompanyName ?? $brand['brandCompanyName'];
    $brandCompanyId = $brandCompanyId ?? $brand['brandCompanyId'];
    $brandCompanyAddress = $brandCompanyAddress ?? $brand['brandCompanyAddress'];
    $brandCompanyEmail = $brandCompanyEmail ?? $brand['brandCompanyEmail'];
    $brandCompanyPhone = $brandCompanyPhone ?? $brand['brandCompanyPhone'];
@endphp
<style>
    .pdf-brand { width: 100%; border-collapse: collapse; margin: 0 0 12px; border-bottom: 2px solid #111111; }
    .pdf-brand td { border: none; vertical-align: middle; padding: 0 0 8px; }
    .pdf-brand .logo-cell { width: 34mm; }
    .pdf-brand .logo-cell img { max-height: 14mm; max-width: 32mm; }
    .pdf-brand .info-cell { text-align: left; }
    .pdf-brand .company { font-size: 12px; font-weight: 700; margin: 0; color: #111111; }
    .pdf-brand .meta { font-size: 8px; color: #475569; margin: 1px 0 0; }
</style>
<table class="pdf-brand">
    <tr>
        <td class="logo-cell">
            @if (! empty($logoDataUri))
                <img src="{{ $logoDataUri }}" alt="Futura Textiles">
            @endif
        </td>
        <td class="info-cell">
            <div class="company">{{ $brandCompanyName }}</div>
            @if ($brandCompanyId !== '')
                <div class="meta">{{ $brandCompanyId }}</div>
            @endif
            @if ($brandCompanyAddress !== '')
                <div class="meta">{{ $brandCompanyAddress }}</div>
            @endif
        </td>
    </tr>
</table>
