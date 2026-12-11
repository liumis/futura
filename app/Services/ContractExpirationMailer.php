<?php

namespace App\Services;

use App\Enums\SystemEmailType;
use App\Models\EmployeeContract;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class ContractExpirationMailer
{
    /**
     * @param  'one_month'  $stage
     * @param  'employee'|'responsible'  $audience
     */
    public static function send(
        string $email,
        EmployeeContract $contract,
        string $employeeName,
        string $validToDateLabel,
        string $url,
        string $stage,
        string $audience,
        ?User $recipient = null,
    ): void {
        $email = trim($email);

        if ($email === '') {
            return;
        }

        $isEmployee = $audience === 'employee';
        $subject = $isEmployee
            ? 'Your fixed-term contract ends in 1 month'
            : 'Fixed-term contract ending in 1 month: '.$employeeName;

        $body = implode("\n", array_filter([
            $isEmployee
                ? 'Your fixed-term employment contract ends in one month.'
                : 'A fixed-term employment contract ends in one month.',
            '',
            'Employee: '.$employeeName,
            'Valid to: '.$validToDateLabel,
            '',
            'Open in admin: '.$url,
        ], static fn (string $line): bool => trim($line) !== ''));

        $from = SystemMail::resolveFrom();
        $fromFormatted = sprintf('%s <%s>', $from['name'], $from['address']);

        if (! SystemMail::canSend(SystemEmailType::ContractExpiration)) {
            EmailLogWriter::logManual(
                to: $email,
                subject: $subject,
                body: $body,
                from: $fromFormatted,
                bodyAppendix: EmailTestMode::isEnabled()
                    ? EmailTestMode::blockedMessage()
                    : SystemMail::disabledMessage(SystemEmailType::ContractExpiration),
            );

            return;
        }

        Mail::raw($body, function ($message) use ($email, $subject, $from): void {
            $message->to($email)->subject($subject);
            $message->from($from['address'], $from['name']);
        });
    }
}
