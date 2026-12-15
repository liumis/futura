<?php

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Models\WorkScheduleEntry;
use App\Services\LocalFileDocumentStore;
use Illuminate\Database\Migrations\Migration;

/**
 * The accountant's leave register is the annual-leave source.
 * Drop Deividas Arman's 2026-08-26–28 row (it is not in the register and was unpaid)
 * and replace the stored register workbook.
 * Snapshot: database/data/atostogos/Darbuotoju atostogos.xlsx
 */
return new class extends Migration
{
    private const ANNUAL = 'Kasmetinės atostogos';

    private const REGISTER = 'Darbuotojų atostogų registras (2026-12-14)';

    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        $this->dropUnregisteredAugustLeave();
        $this->fillMissingContractStarts();

        $path = database_path('data/atostogos/Darbuotoju atostogos.xlsx');
        if (is_file($path)) {
            LocalFileDocumentStore::store(
                $path,
                self::ANNUAL,
                self::REGISTER,
                '2026-12-14',
                'Darbuotoju atostogos.xlsx',
                replaceExisting: true,
            );
        }
    }

    public function down(): void
    {
        // The removed leave is not recreated. The register file stays on SharePoint.
    }

    private function dropUnregisteredAugustLeave(): void
    {
        $employeeId = Employee::query()->where('name', 'Deividas')->where('surname', 'Arman')->value('id');
        $typeId = LeaveRequestType::query()->where('name', self::ANNUAL)->value('id');
        if ($employeeId === null || $typeId === null) {
            return;
        }

        $leave = LeaveRequest::query()
            ->where('employee_id', $employeeId)
            ->where('leave_request_type_id', $typeId)
            ->whereDate('date_from', '2026-08-26')
            ->whereDate('date_to', '2026-08-28')
            ->whereNull('payment_gross')
            ->first();

        if ($leave === null) {
            return;
        }

        $leave->delete();

        WorkScheduleEntry::query()
            ->whereHas('workSchedule', fn ($query) => $query->where('employee_id', $employeeId))
            ->whereDate('work_date', '>=', '2026-08-26')
            ->whereDate('work_date', '<=', '2026-08-28')
            ->where('hours', '>', 0)
            ->where('actual_hours', 0)
            ->get()
            ->each(function (WorkScheduleEntry $entry) use ($employeeId): void {
                $covered = LeaveRequest::query()
                    ->where('employee_id', $employeeId)
                    ->whereDate('date_from', '<=', $entry->work_date)
                    ->whereDate('date_to', '>=', $entry->work_date)
                    ->exists();

                if ($covered) {
                    return;
                }

                $entry->forceFill(['actual_hours' => $entry->hours])->save();
            });
    }

    private function fillMissingContractStarts(): void
    {
        $starts = [
            ['Deividas', 'Arman', '2025-03-03'],
            ['Žaneta', 'Jocienė', '2026-05-09'],
            ['Kristina', 'Arman', '2026-05-20'],
        ];

        foreach ($starts as [$name, $surname, $date]) {
            $employee = Employee::query()->where('name', $name)->where('surname', $surname)->first();
            if ($employee === null || filled($employee->contract_start_date)) {
                continue;
            }

            $employee->forceFill(['contract_start_date' => $date])->save();
        }
    }
};
