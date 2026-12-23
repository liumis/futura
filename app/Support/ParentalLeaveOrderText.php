<?php

namespace App\Support;

use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Services\DocumentTemplateRenderer;
use App\Services\ParentalLeaveCalculator;
use Illuminate\Support\Carbon;

/**
 * Bilingual director's order for an additional rest day (DK 138).
 */
final class ParentalLeaveOrderText
{
    /**
     * @return array<string, string>
     */
    public static function for(LeaveRequest $leave): array
    {
        $leave->loadMissing(['employee', 'leaveRequestType', 'document', 'orderDocument']);
        $employee = $leave->employee instanceof Employee ? $leave->employee : null;
        $director = LeaveRequestPrasymasText::generalManager();
        $template = DocumentTemplate::findByKey(DocumentTemplate::KEY_LEAVE_REQUEST_ISAKYMAS);

        $from = filled($leave->date_from) ? Carbon::parse($leave->date_from)->startOfDay() : null;
        $to = filled($leave->date_to) ? Carbon::parse($leave->date_to)->startOfDay() : $from;
        $orderDate = DirectorLeaveOrder::orderDate($leave);
        $requestDate = DirectorLeaveOrder::requestDate($leave);
        $orderNumber = self::orderNumber($leave);
        $header = DirectorLeaveOrder::companyHeader();

        $employeeName = $employee?->fullName() ?: '—';
        $positionLt = LithuanianPersonName::normalizePosition($employee?->positionLt());
        $positionEn = trim((string) ($employee?->positionEn() ?? ''));
        $oneDay = $from !== null && $to !== null && $from->equalTo($to);

        $varsLt = [
            'position_dative' => LithuanianPersonName::positionDativeFor($employee?->positionLt(), $employeeName),
            'employee_dative' => LithuanianPersonName::dative($employeeName),
            'employee_genitive' => LithuanianPersonName::genitive($employeeName),
            'leave_date' => $from !== null ? DirectorLeaveOrder::dateLt($from) : '—',
            'from' => $from !== null ? DirectorLeaveOrder::dateLt($from) : '—',
            'to' => $to !== null ? DirectorLeaveOrder::dateLt($to) : '—',
            'request_date' => DirectorLeaveOrder::dateLt($requestDate),
        ];
        $varsEn = [
            'position' => $positionEn !== '' ? mb_strtolower($positionEn) : $positionLt,
            'employee' => $employeeName,
            'leave_date' => $from !== null ? LeaveRequestPrasymasText::longDateEn($from) : '—',
            'from' => $from !== null ? LeaveRequestPrasymasText::longDateEn($from) : '—',
            'to' => $to !== null ? LeaveRequestPrasymasText::longDateEn($to) : '—',
            'request_date' => LeaveRequestPrasymasText::longDateEn($requestDate),
        ];

        $bodyKeyLt = $oneDay ? 'parental_body_lt' : 'parental_body_range_lt';
        $bodyKeyEn = $oneDay ? 'parental_body_en' : 'parental_body_range_en';
        $defaultLt = $oneDay
            ? 'Suteikti {{position_dative}} {{employee_dative}} papildomą apmokamą poilsio dieną pagal Darbo kodekso 138 straipsnį {{leave_date}}, pagal {{employee_genitive}} {{request_date}} prašymą.'
            : 'Suteikti {{position_dative}} {{employee_dative}} papildomas apmokamas poilsio dienas pagal Darbo kodekso 138 straipsnį nuo {{from}} iki {{to}} imtinai, pagal {{employee_genitive}} {{request_date}} prašymą.';
        $defaultEn = $oneDay
            ? 'Grant {{position}} {{employee}} an additional paid day of rest under Article 138 of the Labour Code on {{leave_date}}, pursuant to {{employee}}\'s request of {{request_date}}.'
            : 'Grant {{position}} {{employee}} additional paid days of rest under Article 138 of the Labour Code from {{from}} to {{to}} inclusive, pursuant to {{employee}}\'s request of {{request_date}}.';

        if ($varsLt['position_dative'] === '') {
            $defaultLt = str_replace('{{position_dative}} ', '', $defaultLt);
        }
        if ($varsEn['position'] === '') {
            $defaultEn = str_replace('{{position}} ', '', $defaultEn);
        }

        return [
            'companyName' => $header['companyName'],
            'companyLineLt' => $header['companyLineLt'],
            'companyLineEn' => $header['companyLineEn'],
            'headingLt' => DocumentTemplateRenderer::field($template, 'parental_heading_lt', [], 'DIREKTORIAUS'),
            'headingEn' => DocumentTemplateRenderer::field($template, 'parental_heading_en', [], "DIRECTOR'S"),
            'titleLt' => DocumentTemplateRenderer::field($template, 'parental_title_lt', [], 'ĮSAKYMAS'),
            'titleEn' => DocumentTemplateRenderer::field($template, 'parental_title_en', [], 'ORDER'),
            'subjectLt' => DocumentTemplateRenderer::field($template, 'parental_subject_lt', [], 'DĖL PAPILDOMOS POILSIO DIENOS SUTEIKIMO'),
            'subjectEn' => DocumentTemplateRenderer::field($template, 'parental_subject_en', [], 'ON GRANTING AN ADDITIONAL DAY OF REST'),
            'dateLineLt' => DirectorLeaveOrder::dateLt($orderDate).' Nr. '.$orderNumber,
            'dateLineEn' => LeaveRequestPrasymasText::longDateEn($orderDate).' No. '.$orderNumber,
            'place' => $header['place'],
            'bodyLt' => DocumentTemplateRenderer::field($template, $bodyKeyLt, $varsLt, $defaultLt),
            'bodyEn' => DocumentTemplateRenderer::field($template, $bodyKeyEn, $varsEn, $defaultEn),
            'directorTitleLt' => $director?->positionLt() ?: 'Direktorius',
            'directorTitleEn' => $director?->positionEn() ?: 'Director',
            'directorName' => $director?->fullName() ?: '—',
            'orderNumber' => $orderNumber,
        ];
    }

    public static function orderNumber(LeaveRequest $leave): string
    {
        return DirectorLeaveOrder::orderNumber($leave);
    }

    public static function documentName(LeaveRequest $leave): string
    {
        return 'Įsakymas Nr. '.self::orderNumber($leave).' — Dėl papildomos poilsio dienos suteikimo';
    }

    public static function isParental(LeaveRequest $leave): bool
    {
        $leave->loadMissing('leaveRequestType');

        return ParentalLeaveCalculator::isParentalType($leave->leaveRequestType);
    }
}
