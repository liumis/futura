<?php

namespace App\Services;

use App\Enums\EmployeeContractStatus;
use App\Enums\EmployeeStatus;
use App\Enums\NotificationType;
use App\Filament\Admin\Resources\EmployeeContracts\EmployeeContractResource;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\User;
use App\Notifications\ContractExpirationNotification;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class ContractExpirationNotifier
{
    public const STAGE_ONE_MONTH = 'one_month';

    /**
     * Notify employee + responsible users for fixed-term contracts ending in 1 month.
     *
     * @return int Number of recipient deliveries (in-app and/or mail attempts).
     */
    public static function run(?Carbon $baseDate = null): int
    {
        $base = ($baseDate ?? now())->copy()->startOfDay();
        $validToDate = $base->copy()->addMonthNoOverflow()->toDateString();

        $contracts = EmployeeContract::query()
            ->where('status', EmployeeContractStatus::Signed)
            ->whereNotNull('valid_to')
            ->whereNull('termination_date')
            ->whereDate('valid_to', $validToDate)
            ->whereHas('employee', function ($query): void {
                $query->where('status', EmployeeStatus::Active);
            })
            ->with(['employee.user'])
            ->get();

        if ($contracts->isEmpty()) {
            return 0;
        }

        $responsibleUsers = self::responsibleRecipients();
        $sent = 0;

        foreach ($contracts as $contract) {
            if (self::alreadyNotified($contract, self::STAGE_ONE_MONTH)) {
                continue;
            }

            self::markNotified($contract, self::STAGE_ONE_MONTH);

            $employee = $contract->employee;
            if (! $employee instanceof Employee) {
                continue;
            }

            $employeeName = $employee->fullName();
            $validTo = $contract->valid_to;
            $validToLabel = $validTo instanceof \Carbon\CarbonInterface
                ? $validTo->toDateString()
                : (filled($validTo) ? Carbon::parse((string) $validTo)->toDateString() : $validToDate);
            $url = self::contractUrl($contract);

            $employeeUser = $employee->user;
            if ($employeeUser instanceof User) {
                $sent += self::notifyUser(
                    user: $employeeUser,
                    contract: $contract,
                    employeeName: $employeeName,
                    validToLabel: $validToLabel,
                    url: $url,
                    audience: 'employee',
                );
            } elseif (filled($employee->email)) {
                self::sendMailOnly(
                    email: (string) $employee->email,
                    contract: $contract,
                    employeeName: $employeeName,
                    validToLabel: $validToLabel,
                    url: $url,
                    audience: 'employee',
                );
                $sent++;
            }

            foreach ($responsibleUsers as $user) {
                if ($employeeUser instanceof User && (int) $user->getKey() === (int) $employeeUser->getKey()) {
                    continue;
                }

                $sent += self::notifyUser(
                    user: $user,
                    contract: $contract,
                    employeeName: $employeeName,
                    validToLabel: $validToLabel,
                    url: $url,
                    audience: 'responsible',
                );
            }
        }

        return $sent;
    }

    /**
     * Staff who opted in to fixed-term contract ending alerts.
     *
     * @return Collection<int, User>
     */
    public static function responsibleRecipients(): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', User::ROLE_CUSTOMER))
            ->with('roles')
            ->get()
            ->filter(fn (User $user): bool => $user->wantsNotification(NotificationType::ContractExpiration))
            ->values();
    }

    /**
     * @param  'employee'|'responsible'  $audience
     */
    protected static function notifyUser(
        User $user,
        EmployeeContract $contract,
        string $employeeName,
        string $validToLabel,
        string $url,
        string $audience,
    ): int {
        $delivered = 0;

        try {
            $notification = new ContractExpirationNotification(
                contractId: (int) $contract->getKey(),
                employeeName: $employeeName,
                url: $url,
                validToDateLabel: $validToLabel,
                stage: self::STAGE_ONE_MONTH,
                audience: $audience,
            );

            $payload = $notification->toArray($user);
            $metadata = [
                'employee_contract_id' => (int) $contract->getKey(),
                'stage' => self::STAGE_ONE_MONTH,
                'audience' => $audience,
                'valid_to' => $validToLabel,
            ];

            $user->notify($notification);

            NotificationLogWriter::log(
                recipient: $user,
                channel: 'database',
                notificationType: 'contract_expiration',
                title: (string) ($payload['title'] ?? 'Fixed-term contract ending'),
                body: (string) ($payload['body'] ?? ''),
                url: $url,
                metadata: $metadata,
            );

            $email = trim((string) ($user->email ?? ''));
            if ($email !== '') {
                ContractExpirationMailer::send(
                    email: $email,
                    contract: $contract,
                    employeeName: $employeeName,
                    validToDateLabel: $validToLabel,
                    url: $url,
                    stage: self::STAGE_ONE_MONTH,
                    audience: $audience,
                    recipient: $user,
                );

                NotificationLogWriter::log(
                    recipient: $user,
                    channel: 'mail',
                    notificationType: 'contract_expiration',
                    title: (string) ($payload['title'] ?? 'Fixed-term contract ending'),
                    body: (string) ($payload['body'] ?? ''),
                    url: $url,
                    metadata: $metadata,
                );
            }

            $delivered = 1;
        } catch (Throwable $exception) {
            report($exception);
        }

        return $delivered;
    }

    /**
     * @param  'employee'|'responsible'  $audience
     */
    protected static function sendMailOnly(
        string $email,
        EmployeeContract $contract,
        string $employeeName,
        string $validToLabel,
        string $url,
        string $audience,
    ): void {
        try {
            ContractExpirationMailer::send(
                email: $email,
                contract: $contract,
                employeeName: $employeeName,
                validToDateLabel: $validToLabel,
                url: $url,
                stage: self::STAGE_ONE_MONTH,
                audience: $audience,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    protected static function contractUrl(EmployeeContract $contract): string
    {
        try {
            return EmployeeContractResource::getUrl('edit', ['record' => $contract]);
        } catch (Throwable) {
            return url('/admin/employee-contracts/'.$contract->getKey().'/edit');
        }
    }

    protected static function alreadyNotified(EmployeeContract $contract, string $stage): bool
    {
        return DB::table('employee_contract_expiration_notices')
            ->where('employee_contract_id', $contract->getKey())
            ->where('stage', $stage)
            ->exists();
    }

    protected static function markNotified(EmployeeContract $contract, string $stage): void
    {
        DB::table('employee_contract_expiration_notices')->insert([
            'employee_contract_id' => $contract->getKey(),
            'stage' => $stage,
            'notified_at' => now(),
        ]);
    }
}
