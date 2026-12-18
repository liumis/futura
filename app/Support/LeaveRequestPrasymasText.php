<?php

namespace App\Support;

use App\Enums\LeavePaymentTiming;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Services\AnnualLeaveBalance;
use Illuminate\Support\Carbon;

/**
 * Formal bilingual leave-request (prašymas) wording matching the company template.
 */
final class LeaveRequestPrasymasText
{
    /**
     * @return array{
     *     directorTitle: string,
     *     directorName: string,
     *     addresseeLt: string,
     *     addresseeEn: string,
     *     titleLt: string,
     *     titleEn: string,
     *     documentDate: string,
     *     bodyLt: string,
     *     bodyEn: string,
     *     paymentLt: ?string,
     *     paymentEn: ?string,
     *     showPayment: bool,
     *     workingDays: int
     * }
     */
    public static function for(LeaveRequest $leave, ?Employee $director = null): array
    {
        $leave->loadMissing(['employee', 'leaveRequestType']);
        $type = $leave->leaveRequestType instanceof LeaveRequestType
            ? $leave->leaveRequestType
            : null;
        $isAnnual = AnnualLeaveBalance::isAnnualType($type);

        $from = filled($leave->date_from) ? Carbon::parse($leave->date_from)->startOfDay() : null;
        $to = filled($leave->date_to) ? Carbon::parse($leave->date_to)->startOfDay() : null;
        $workingDays = ($from !== null && $to !== null)
            ? AnnualLeaveBalance::countWorkingDays($from, $to)
            : 0;

        $leaveTypeLt = $type !== null ? trim((string) $type->name) : '';
        if ($leaveTypeLt === '') {
            $leaveTypeLt = $isAnnual ? AnnualLeaveBalance::TYPE_NAME : 'atostogas';
        }

        $director ??= self::generalManager();
        $directorName = $director?->fullName() ?: '—';
        $directorTitle = PdfBilingual::pair(
            $director?->positionLt() ?: 'Direktorius',
            $director?->positionEn() ?: 'Director',
        );

        $dayPhraseLt = self::workingDaysPhraseLt($workingDays);
        $dayPhraseEn = self::workingDaysPhraseEn($workingDays);

        $fromLt = $from !== null ? self::longDateLt($from) : '—';
        $toLt = $to !== null ? self::longDateLt($to) : '—';
        $fromEn = $from !== null ? self::longDateEn($from) : '—';
        $toEn = $to !== null ? self::longDateEn($to) : '—';

        if ($isAnnual) {
            $titleLt = 'DĖL KASMETINIŲ ATOSTOGŲ';
            $titleEn = 'FOR ANNUAL LEAVE';
            $bodyLt = 'Prašau suteikti man kasmetines atostogas '.$dayPhraseLt
                .', nuo '.$fromLt.' iki '.$toLt.' imtinai.';
            $bodyEn = 'Please grant me annual leave for '.$dayPhraseEn
                .', from '.$fromEn.' to '.$toEn.' inclusive.';
        } else {
            $titleLt = 'DĖL: '.mb_strtoupper($leaveTypeLt);
            $titleEn = 'REGARDING: '.$leaveTypeLt;
            $bodyLt = 'Prašau suteikti man '.$leaveTypeLt.' '.$dayPhraseLt
                .', nuo '.$fromLt.' iki '.$toLt.' imtinai.';
            $bodyEn = 'Please grant me '.$leaveTypeLt.' for '.$dayPhraseEn
                .', from '.$fromEn.' to '.$toEn.' inclusive.';
        }

        $timing = $leave->usesLeavePayTiming() && $leave->payment_timing instanceof LeavePaymentTiming
            ? $leave->payment_timing
            : null;

        $salaryMonth = $from !== null ? $from : now();
        $paymentLt = null;
        $paymentEn = null;

        if ($timing instanceof LeavePaymentTiming) {
            [$paymentLt, $paymentEn] = self::paymentSentences($timing, $salaryMonth);
        }

        $documentDate = ($leave->created_at instanceof Carbon ? $leave->created_at : now())
            ->format('Y.m.d');

        return [
            'directorTitle' => $directorTitle,
            'directorName' => $directorName,
            'addresseeLt' => 'Direktoriui',
            'addresseeEn' => 'To the Director',
            'titleLt' => $titleLt,
            'titleEn' => $titleEn,
            'documentDate' => $documentDate,
            'bodyLt' => $bodyLt,
            'bodyEn' => $bodyEn,
            'paymentLt' => $paymentLt,
            'paymentEn' => $paymentEn,
            'showPayment' => $timing instanceof LeavePaymentTiming,
            'workingDays' => $workingDays,
        ];
    }

    public static function generalManager(): ?Employee
    {
        return Employee::query()
            ->where('is_general_manager', true)
            ->orderBy('id')
            ->first();
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function paymentSentences(LeavePaymentTiming $timing, Carbon $salaryMonth): array
    {
        return match ($timing) {
            LeavePaymentTiming::WithSalary => [
                'Atostoginius, prašau išmokėti kartu su '.self::monthGenitiveLt($salaryMonth).' mėn. atlyginimu.',
                'Please pay the holiday pay together with the '.self::monthNameEn($salaryMonth).' salary.',
            ],
            LeavePaymentTiming::BeforeLeave => [
                'Atostoginius, prašau išmokėti prieš atostogas.',
                'Please pay the holiday pay before the leave starts.',
            ],
        };
    }

    public static function workingDaysPhraseLt(int $days): string
    {
        $days = max(0, $days);
        $word = self::numberWordLtAccusative($days);
        $noun = self::dayNounLt($days);

        return $days.' ('.$word.') '.$noun;
    }

    public static function workingDaysPhraseEn(int $days): string
    {
        $days = max(0, $days);
        $word = self::numberWordEn($days);
        $noun = $days === 1 ? 'working day' : 'working days';

        return $days.' ('.$word.') '.$noun;
    }

    public static function longDateLt(Carbon $date): string
    {
        return $date->format('Y').' m. '.self::monthGenitiveLt($date).' '.$date->format('j').' d.';
    }

    public static function longDateEn(Carbon $date): string
    {
        return $date->format('j').' '.self::monthNameEn($date).' '.$date->format('Y');
    }

    public static function monthGenitiveLt(Carbon $date): string
    {
        return match ((int) $date->month) {
            1 => 'sausio',
            2 => 'vasario',
            3 => 'kovo',
            4 => 'balandžio',
            5 => 'gegužės',
            6 => 'birželio',
            7 => 'liepos',
            8 => 'rugpjūčio',
            9 => 'rugsėjo',
            10 => 'spalio',
            11 => 'lapkričio',
            default => 'gruodžio',
        };
    }

    public static function monthNameEn(Carbon $date): string
    {
        return $date->format('F');
    }

    private static function dayNounLt(int $days): string
    {
        $mod100 = $days % 100;
        $mod10 = $days % 10;

        if ($days === 0 || ($mod100 >= 10 && $mod100 <= 20) || $mod10 === 0) {
            return 'darbo dienų';
        }

        if ($mod10 === 1) {
            return 'darbo dieną';
        }

        return 'darbo dienas';
    }

    private static function numberWordLtAccusative(int $n): string
    {
        $map = [
            0 => 'nulis',
            1 => 'vieną',
            2 => 'dvi',
            3 => 'tris',
            4 => 'keturias',
            5 => 'penkias',
            6 => 'šešias',
            7 => 'septynias',
            8 => 'aštuonias',
            9 => 'devynias',
            10 => 'dešimt',
            11 => 'vienuolika',
            12 => 'dvylika',
            13 => 'trylika',
            14 => 'keturiolika',
            15 => 'penkiolika',
            16 => 'šešiolika',
            17 => 'septyniolika',
            18 => 'aštuoniolika',
            19 => 'devyniolika',
            20 => 'dvidešimt',
            30 => 'trisdešimt',
        ];

        if (isset($map[$n])) {
            return $map[$n];
        }

        if ($n > 20 && $n < 30) {
            return 'dvidešimt '.$map[$n - 20];
        }

        if ($n > 30 && $n < 40) {
            return 'trisdešimt '.$map[$n - 30];
        }

        return (string) $n;
    }

    private static function numberWordEn(int $n): string
    {
        $map = [
            0 => 'zero',
            1 => 'one',
            2 => 'two',
            3 => 'three',
            4 => 'four',
            5 => 'five',
            6 => 'six',
            7 => 'seven',
            8 => 'eight',
            9 => 'nine',
            10 => 'ten',
            11 => 'eleven',
            12 => 'twelve',
            13 => 'thirteen',
            14 => 'fourteen',
            15 => 'fifteen',
            16 => 'sixteen',
            17 => 'seventeen',
            18 => 'eighteen',
            19 => 'nineteen',
            20 => 'twenty',
            30 => 'thirty',
        ];

        if (isset($map[$n])) {
            return $map[$n];
        }

        if ($n > 20 && $n < 30) {
            return 'twenty-'.$map[$n - 20];
        }

        if ($n > 30 && $n < 40) {
            return 'thirty-'.$map[$n - 30];
        }

        return (string) $n;
    }
}
