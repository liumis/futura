<?php

namespace App\Support;

use App\Enums\LeavePaymentTiming;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Services\AnnualLeaveBalance;
use App\Services\DocumentTemplateRenderer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Bilingual director's order for annual leave, following order Nr. 13.
 */
final class AnnualLeaveOrderText
{
    /**
     * @return array<string, mixed>
     */
    public static function for(LeaveRequest $leave): array
    {
        return self::forLeaves(self::leavesOnOrder($leave));
    }

    public static function isAnnual(LeaveRequest $leave): bool
    {
        $leave->loadMissing('leaveRequestType');
        $type = $leave->leaveRequestType;

        return AnnualLeaveBalance::isAnnualType($type instanceof LeaveRequestType ? $type : null);
    }

    public static function documentName(LeaveRequest $leave): string
    {
        return 'Įsakymas Nr. '.DirectorLeaveOrder::orderNumber($leave).' — Dėl kasmetinių atostogų';
    }

    /**
     * @return Collection<int, LeaveRequest>
     */
    public static function leavesOnOrder(LeaveRequest $leave): Collection
    {
        $leave->loadMissing(['employee', 'leaveRequestType', 'document', 'orderDocument']);

        if (! filled($leave->order_document_id)) {
            return collect([$leave]);
        }

        $siblings = LeaveRequest::query()
            ->with(['employee', 'leaveRequestType', 'document', 'orderDocument'])
            ->where('order_document_id', $leave->order_document_id)
            ->orderBy('id')
            ->get()
            ->filter(fn (LeaveRequest $sibling): bool => self::isAnnual($sibling))
            ->values();

        return $siblings->isEmpty() ? collect([$leave]) : $siblings;
    }

    /**
     * @param  Collection<int, LeaveRequest>  $leaves
     * @return array<string, mixed>
     */
    private static function forLeaves(Collection $leaves): array
    {
        $leave = $leaves->first();
        if (! $leave instanceof LeaveRequest) {
            $leave = new LeaveRequest;
        }

        $director = LeaveRequestPrasymasText::generalManager();
        $template = DocumentTemplate::findByKey(DocumentTemplate::KEY_LEAVE_REQUEST_ISAKYMAS);
        $orderDate = DirectorLeaveOrder::orderDate($leave);
        $orderNumber = DirectorLeaveOrder::orderNumber($leave);
        $header = DirectorLeaveOrder::companyHeader();

        $paragraphsLt = [];
        $paragraphsEn = [];
        foreach ($leaves as $item) {
            $paragraphsLt[] = self::grantLt($item, $template);
            $paragraphsEn[] = self::grantEn($item, $template);
        }

        [$paymentLt, $paymentEn] = self::paymentLines($leaves, $template);

        return [
            'companyName' => $header['companyName'],
            'companyLineLt' => $header['companyLineLt'],
            'companyLineEn' => $header['companyLineEn'],
            'headingLt' => DocumentTemplateRenderer::field($template, 'annual_heading_lt', [], 'DIREKTORIAUS'),
            'headingEn' => DocumentTemplateRenderer::field($template, 'annual_heading_en', [], "DIRECTOR'S"),
            'titleLt' => DocumentTemplateRenderer::field($template, 'annual_title_lt', [], 'ĮSAKYMAS'),
            'titleEn' => DocumentTemplateRenderer::field($template, 'annual_title_en', [], 'ORDER'),
            'subjectLt' => DocumentTemplateRenderer::field($template, 'annual_subject_lt', [], 'DĖL KASMETINIŲ ATOSTOGŲ'),
            'subjectEn' => DocumentTemplateRenderer::field($template, 'annual_subject_en', [], 'ON ANNUAL LEAVE'),
            'dateLineLt' => DirectorLeaveOrder::dateLt($orderDate).' Nr. '.$orderNumber,
            'dateLineEn' => LeaveRequestPrasymasText::longDateEn($orderDate).' No. '.$orderNumber,
            'place' => $header['place'],
            'bodyLt' => $paragraphsLt[0] ?? '',
            'bodyEn' => $paragraphsEn[0] ?? '',
            'paragraphsLt' => $paragraphsLt,
            'paragraphsEn' => $paragraphsEn,
            'paymentLt' => $paymentLt,
            'paymentEn' => $paymentEn,
            'directorTitleLt' => $director?->positionLt() ?: 'Direktorius',
            'directorTitleEn' => $director?->positionEn() ?: 'Director',
            'directorName' => $director?->fullName() ?: '—',
            'orderNumber' => $orderNumber,
            'compact' => count($paragraphsLt) > 1,
        ];
    }

    private static function grantLt(LeaveRequest $leave, DocumentTemplate|array|null $template): string
    {
        $vars = self::varsLt($leave);
        $default = 'Suteikiu {{position_dative}} {{employee_dative}} kasmetines atostogas {{days_phrase}}, nuo {{from}} iki {{to}}, pagal {{employee_genitive}} {{request_date}} prašymą.';
        if ($vars['position_dative'] === '') {
            $default = str_replace('{{position_dative}} ', '', $default);
        }

        return DocumentTemplateRenderer::field($template, 'annual_body_lt', $vars, $default);
    }

    private static function grantEn(LeaveRequest $leave, DocumentTemplate|array|null $template): string
    {
        $vars = self::varsEn($leave);
        $default = 'I grant {{position}} {{employee}} annual leave of {{days_phrase}} from {{from}} to {{to}}, pursuant to {{employee}}\'s request of {{request_date}}.';
        if ($vars['position'] === '') {
            $default = str_replace('{{position}} ', '', $default);
        }

        return DocumentTemplateRenderer::field($template, 'annual_body_en', $vars, $default);
    }

    /**
     * @return array<string, string>
     */
    private static function varsLt(LeaveRequest $leave): array
    {
        $employee = $leave->employee instanceof Employee ? $leave->employee : null;
        $employeeName = $employee?->fullName() ?: '—';
        [$from, $to, $days] = self::period($leave);
        $requestDate = DirectorLeaveOrder::requestDate($leave);

        return [
            'position_dative' => LithuanianPersonName::positionDativeFor($employee?->positionLt(), $employeeName),
            'employee_dative' => LithuanianPersonName::dative($employeeName),
            'employee_genitive' => LithuanianPersonName::genitive($employeeName),
            'days_phrase' => LeaveRequestPrasymasText::workingDaysPhraseLt($days),
            'from' => $from !== null ? DirectorLeaveOrder::dateLt($from) : '—',
            'to' => $to !== null ? DirectorLeaveOrder::dateLt($to) : '—',
            'request_date' => DirectorLeaveOrder::dateLt($requestDate),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function varsEn(LeaveRequest $leave): array
    {
        $employee = $leave->employee instanceof Employee ? $leave->employee : null;
        $employeeName = $employee?->fullName() ?: '—';
        $positionLt = LithuanianPersonName::normalizePosition($employee?->positionLt());
        $positionEn = trim((string) ($employee?->positionEn() ?? ''));
        [$from, $to, $days] = self::period($leave);
        $requestDate = DirectorLeaveOrder::requestDate($leave);

        return [
            'position' => $positionEn !== '' ? mb_strtolower($positionEn) : $positionLt,
            'employee' => $employeeName,
            'days_phrase' => LeaveRequestPrasymasText::workingDaysPhraseEn($days),
            'from' => $from !== null ? LeaveRequestPrasymasText::longDateEn($from) : '—',
            'to' => $to !== null ? LeaveRequestPrasymasText::longDateEn($to) : '—',
            'request_date' => LeaveRequestPrasymasText::longDateEn($requestDate),
        ];
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon, 2: int}
     */
    private static function period(LeaveRequest $leave): array
    {
        $from = filled($leave->date_from) ? Carbon::parse($leave->date_from)->startOfDay() : null;
        $to = filled($leave->date_to) ? Carbon::parse($leave->date_to)->startOfDay() : $from;
        $days = ($from !== null && $to !== null)
            ? AnnualLeaveBalance::countWorkingDays($from, $to)
            : 0;

        return [$from, $to, $days];
    }

    /**
     * @param  Collection<int, LeaveRequest>  $leaves
     * @return array{0: string, 1: string}
     */
    private static function paymentLines(Collection $leaves, DocumentTemplate|array|null $template): array
    {
        $linesLt = [];
        $linesEn = [];

        foreach ($leaves as $leave) {
            $timing = $leave->payment_timing instanceof LeavePaymentTiming
                ? $leave->payment_timing
                : LeavePaymentTiming::WithSalary;
            $from = filled($leave->date_from) ? Carbon::parse($leave->date_from)->startOfDay() : Carbon::today();
            $monthLt = LeaveRequestPrasymasText::monthGenitiveLt($from);
            $monthEn = LeaveRequestPrasymasText::monthNameEn($from);

            if ($timing === LeavePaymentTiming::BeforeLeave) {
                $linesLt[] = DocumentTemplateRenderer::field(
                    $template,
                    'annual_payment_before_leave_lt',
                    [],
                    'Atostoginius išmokėti prieš atostogas.',
                );
                $linesEn[] = DocumentTemplateRenderer::field(
                    $template,
                    'annual_payment_before_leave_en',
                    [],
                    'Pay the holiday pay before the leave starts.',
                );

                continue;
            }

            $linesLt[] = DocumentTemplateRenderer::field(
                $template,
                'annual_payment_with_salary_lt',
                ['salary_month' => $monthLt],
                'Atostoginius išmokėti kartu su atlyginimu už {{salary_month}} mėn.',
            );
            $linesEn[] = DocumentTemplateRenderer::field(
                $template,
                'annual_payment_with_salary_en',
                ['salary_month' => $monthEn],
                'Pay the holiday pay together with the {{salary_month}} salary.',
            );
        }

        return [
            implode(' ', array_values(array_unique($linesLt))),
            implode(' ', array_values(array_unique($linesEn))),
        ];
    }
}
