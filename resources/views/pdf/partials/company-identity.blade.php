@php
    $brand = \App\Services\PdfBranding::data();
    $identityName = trim((string) ($companyName ?? $brandCompanyName ?? $brand['brandCompanyName']));
    $identityId = trim((string) ($companyId ?? $brandCompanyId ?? $brand['brandCompanyId']));
    $identityAddress = trim((string) ($companyAddress ?? $brandCompanyAddress ?? $brand['brandCompanyAddress']));
@endphp
<style>
    .company-identity { margin: 0 0 10px; }
    .company-identity .company { font-weight: 700; }
    .company-identity .company-meta { color: #444444; }
    body.compact .company-identity { margin-bottom: 4px; }
</style>
<div class="company-identity">
    @if ($identityName !== '')
        <div class="company">{{ $identityName }}</div>
    @endif
    @if ($identityId !== '')
        <div class="company-meta">{{ $identityId }}</div>
    @endif
    @if ($identityAddress !== '')
        <div class="company-meta">{{ $identityAddress }}</div>
    @endif
</div>
