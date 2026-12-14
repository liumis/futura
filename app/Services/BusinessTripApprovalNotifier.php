<?php

namespace App\Services;

use App\Enums\SystemEmailType;
use App\Filament\Admin\Resources\BusinessTripRequests\BusinessTripRequestResource;
use App\Models\BusinessTripRequest;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\BusinessTripApprovalNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class BusinessTripApprovalNotifier
{
    public static function defaultApprover(): ?User
    {
        $managers = Employee::query()
            ->where('is_general_manager', true)
            ->orderBy('surname')
            ->orderBy('name')
            ->get();

        foreach ($managers as $employee) {
            $user = self::userForEmployee($employee);
            if ($user instanceof User) {
                return $user;
            }
        }

        return null;
    }

    /**
     * @return array<int|string, string>
     */
    public static function approverOptions(): array
    {
        $users = User::query()
            ->role('admin')
            ->orderBy('name')
            ->orderBy('surname')
            ->get();

        $default = self::defaultApprover();
        if ($default instanceof User && ! $users->contains(
            fn (User $user): bool => (int) $user->getKey() === (int) $default->getKey(),
        )) {
            $users->prepend($default);
        }

        return $users
            ->mapWithKeys(fn (User $user): array => [
                $user->getKey() => $user->displayName(),
            ])
            ->all();
    }

    public static function resolveApproverId(mixed $chosen): ?int
    {
        $chosenId = (int) $chosen;
        if ($chosenId > 0 && User::query()->whereKey($chosenId)->exists()) {
            return $chosenId;
        }

        $default = self::defaultApprover();

        return $default instanceof User ? (int) $default->getKey() : null;
    }

    /**
     * Notify the chosen approver. Skips the person who is submitting the request.
     */
    public static function notify(BusinessTripRequest $trip, ?int $approverId = null): ?User
    {
        $approverId = $approverId ?? (int) ($trip->confirmed_by ?? 0);
        if ($approverId <= 0) {
            return null;
        }

        $actorId = (int) (auth()->id() ?? 0);
        if ($actorId > 0 && $approverId === $actorId) {
            return null;
        }

        $approver = User::query()->find($approverId);
        if (! $approver instanceof User) {
            return null;
        }

        $trip->loadMissing('employee');
        $url = BusinessTripRequestResource::getUrl('edit', ['record' => $trip]);
        $summary = self::summary($trip);

        try {
            $approver->notify(new BusinessTripApprovalNotification(
                businessTripRequestId: (int) $trip->getKey(),
                summary: $summary,
                url: $url,
            ));
        } catch (Throwable $exception) {
            Log::warning('Business trip approval notification failed', [
                'business_trip_request_id' => $trip->getKey(),
                'user_id' => $approver->getKey(),
                'message' => $exception->getMessage(),
            ]);
        }

        self::sendEmail($approver, $trip, $summary, $url);

        return $approver;
    }

    private static function userForEmployee(Employee $employee): ?User
    {
        if (filled($employee->user_id)) {
            $linked = User::query()->find($employee->user_id);
            if ($linked instanceof User) {
                return $linked;
            }
        }

        $emails = array_values(array_unique(array_filter([
            mb_strtolower(trim((string) $employee->email)),
            mb_strtolower(trim((string) $employee->company_email)),
        ])));

        if ($emails !== []) {
            $byEmail = User::query()
                ->where(function ($query) use ($emails): void {
                    foreach ($emails as $email) {
                        $query->orWhereRaw('LOWER(email) = ?', [$email]);
                    }
                })
                ->first();

            if ($byEmail instanceof User) {
                return $byEmail;
            }
        }

        $name = mb_strtolower($employee->fullName());
        if ($name === '') {
            return null;
        }

        return User::query()
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', 'customer'))
            ->orderBy('id')
            ->get()
            ->first(fn (User $user): bool => mb_strtolower($user->fullName()) === $name);
    }

    private static function summary(BusinessTripRequest $trip): string
    {
        $employeeModel = $trip->employee;
        $employee = $employeeModel instanceof Employee ? $employeeModel->fullName() : 'Employee';
        $country = trim((string) ($trip->country_name ?? ''));
        $from = self::dateLabel($trip->date_from);
        $to = self::dateLabel($trip->date_to);
        $place = $country !== '' ? " ({$country})" : '';

        return "{$employee}{$place}: {$from} → {$to}";
    }

    private static function dateLabel(mixed $value): string
    {
        if ($value instanceof Carbon) {
            return $value->toDateString();
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value)->toDateString();
        }

        return '—';
    }

    private static function sendEmail(User $approver, BusinessTripRequest $trip, string $summary, string $url): void
    {
        $email = trim((string) ($approver->email ?? ''));
        if ($email === '') {
            return;
        }

        $subject = 'Business trip awaiting your confirmation';
        $body = implode("\n", [
            'A business trip request needs your confirmation.',
            '',
            $summary,
            '',
            'Open the request to confirm:',
            $url,
        ]);

        try {
            $from = SystemMail::resolveFrom();
        } catch (Throwable $exception) {
            Log::warning('Business trip approval email has no From address', [
                'business_trip_request_id' => $trip->getKey(),
                'message' => $exception->getMessage(),
            ]);

            return;
        }

        $fromAddress = $from['address'];
        $fromName = $from['name'];

        if (! SystemMail::canSend(SystemEmailType::BusinessTripApproval)) {
            EmailLogWriter::logManual(
                to: $email,
                subject: $subject,
                body: $body,
                from: sprintf('%s <%s>', $fromName, $fromAddress),
                bodyAppendix: EmailTestMode::isEnabled()
                    ? EmailTestMode::blockedMessage()
                    : SystemMail::disabledMessage(SystemEmailType::BusinessTripApproval),
            );

            return;
        }

        try {
            Mail::raw($body, function ($message) use ($email, $subject, $fromAddress, $fromName): void {
                $message->to($email)->subject($subject);
                $message->from($fromAddress, $fromName);
            });
        } catch (Throwable $exception) {
            Log::warning('Business trip approval email failed', [
                'business_trip_request_id' => $trip->getKey(),
                'email' => $email,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
