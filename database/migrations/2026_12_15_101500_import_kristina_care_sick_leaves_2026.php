<?php

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Models\WorkScheduleEntry;
use App\Services\LocalFileDocumentStore;
use App\Support\LeaveRequestCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;

/**
 * Kristina Arman care sick leave from NP-SD2 certificate DK345007.
 * Employer paid nothing (reason 06, ligonio slaugymas). Snapshots: database/data/nedarbingumas/
 */
return new class extends Migration
{
    private const TYPE = 'Nedarbingumas ligoniui slaugyti';

    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        $meta = LeaveRequestCatalog::TYPES[self::TYPE];
        $type = LeaveRequestType::query()->updateOrCreate(
            ['name' => self::TYPE],
            [
                'color' => $meta['color'],
                'timesheet_code' => $meta['timesheet_code'],
            ],
        );

        $employee = Employee::query()->where('name', 'Kristina')->where('surname', 'Arman')->first();
        if ($employee === null) {
            return;
        }

        $actorId = User::query()
            ->where('name', 'Deividas')
            ->where('surname', 'Arman')
            ->value('id')
            ?? User::query()->orderBy('id')->value('id');

        $periods = [
            ['2026-10-06', '2026-10-09', '2026-10-09'],
            ['2026-10-10', '2026-10-13', '2026-10-13'],
        ];

        foreach ($periods as [$from, $to, $confirmedOn]) {
            $leave = LeaveRequest::query()
                ->where('employee_id', $employee->getKey())
                ->where('leave_request_type_id', $type->getKey())
                ->whereDate('date_from', $from)
                ->whereDate('date_to', $to)
                ->first() ?? new LeaveRequest;

            $leave->fill([
                'employee_id' => $employee->getKey(),
                'leave_request_type_id' => $type->getKey(),
                'date_from' => $from,
                'date_to' => $to,
                'comment' => $leave->comment ?: 'Importuota iš NP-SD2 pažymos DK345007 (ligonio slaugymas). Darbdavys išmokos neskyrė.',
                'payment_gross' => null,
                'status' => LeaveRequestStatus::Confirmed,
                'confirmed_by' => $leave->confirmed_by ?? $actorId,
                'confirmed_at' => $leave->confirmed_at ?? Carbon::parse($confirmedOn)->startOfDay(),
            ])->save();

            WorkScheduleEntry::query()
                ->whereHas('workSchedule', fn ($query) => $query->where('employee_id', $employee->getKey()))
                ->whereDate('work_date', '>=', $from)
                ->whereDate('work_date', '<=', $to)
                ->where('hours', '>', 0)
                ->update(['actual_hours' => 0]);
        }

        $dir = database_path('data/nedarbingumas');
        $files = [
            'NP-SD2-kristina-arman-2026-10-06-09.pdf' => 'NP-SD2 Kristina Arman 2026-10-06–2026-10-09',
            'NP-SD2-kristina-arman-2026-10-10-13.pdf' => 'NP-SD2 Kristina Arman 2026-10-10–2026-10-13',
        ];
        foreach ($files as $file => $documentName) {
            if (is_file($dir.'/'.$file)) {
                LocalFileDocumentStore::store($dir.'/'.$file, self::TYPE, $documentName, '2026-10-13', $file);
            }
        }
    }

    public function down(): void
    {
        // Irreversible data import.
    }
};
