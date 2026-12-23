<?php

namespace App\Support;

use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\LeaveRequest;
use Illuminate\Support\Carbon;

/**
 * Shared numbering, dates and company lines for director's leave orders.
 */
final class DirectorLeaveOrder
{
    public static function orderNumber(LeaveRequest $leave): string
    {
        $orderDocument = $leave->orderDocument;
        $existing = self::numberFromName($orderDocument instanceof Document ? (string) $orderDocument->name : '');
        if ($existing !== null) {
            return $existing;
        }

        return (string) (self::highestOrderNumber() + 1);
    }

    public static function orderDate(LeaveRequest $leave): Carbon
    {
        $document = $leave->orderDocument;
        if ($document instanceof Document && filled($document->document_date)) {
            return Carbon::parse($document->document_date)->startOfDay();
        }

        if (filled($leave->confirmed_at)) {
            return Carbon::parse($leave->confirmed_at)->startOfDay();
        }

        return Carbon::today();
    }

    public static function requestDate(LeaveRequest $leave): Carbon
    {
        $document = $leave->document;
        if ($document instanceof Document && filled($document->document_date)) {
            return Carbon::parse($document->document_date)->startOfDay();
        }

        if (filled($leave->confirmed_at)) {
            return Carbon::parse($leave->confirmed_at)->startOfDay();
        }

        if (filled($leave->created_at)) {
            return Carbon::parse($leave->created_at)->startOfDay();
        }

        return Carbon::today();
    }

    public static function dateLt(Carbon $date): string
    {
        return $date->format('Y').' m. '.LeaveRequestPrasymasText::monthGenitiveLt($date).' mėn. '.$date->format('j').' d.';
    }

    /**
     * @return array{companyName: string, companyLineLt: string, companyLineEn: string, place: string}
     */
    public static function companyHeader(): array
    {
        $company = CompanySetting::instance();
        $companyName = trim((string) ($company->company_name ?? ''));
        $companyAddress = trim(preg_replace('/\s+/u', ' ', (string) ($company->company_address ?? '')) ?? '');
        $companyCode = trim((string) ($company->company_id ?? ''));

        return [
            'companyName' => $companyName !== '' ? mb_strtoupper($companyName) : 'DARBDAVYS',
            'companyLineLt' => self::companyLine('Įmonės kodas', $companyCode, $companyAddress),
            'companyLineEn' => self::companyLine('Company code', $companyCode, $companyAddress),
            'place' => self::place($companyAddress),
        ];
    }

    public static function numberFromName(string $name): ?string
    {
        if (preg_match('/Nr\.\s*(\d+)(?!\s*-)/u', $name, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private static function companyLine(string $codeLabel, string $code, string $address): string
    {
        $parts = [];
        if ($code !== '') {
            $parts[] = $codeLabel.' '.$code;
        }
        if ($address !== '') {
            $parts[] = $address;
        }

        return implode(', ', $parts);
    }

    private static function place(string $address): string
    {
        if (preg_match('/Šiauliai/u', $address) === 1) {
            return 'Šiauliai';
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $address))));
        $last = $parts === [] ? '' : (string) end($parts);
        $last = trim(preg_replace('/^(LT-)?\d{4,5}\s*/u', '', $last) ?? $last);

        return $last !== '' ? $last : 'Šiauliai';
    }

    private static function highestOrderNumber(): int
    {
        $highest = 0;
        $names = Document::query()
            ->whereHas('documentType', fn ($query) => $query->where('name', 'Įsakymas'))
            ->pluck('name');

        foreach ($names as $name) {
            $number = self::numberFromName((string) $name);
            if ($number !== null) {
                $highest = max($highest, (int) $number);
            }
        }

        return $highest;
    }
}
