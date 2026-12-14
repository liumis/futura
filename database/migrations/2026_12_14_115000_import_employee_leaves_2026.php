<?php

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Models\WorkScheduleEntry;
use App\Services\LocalFileDocumentStore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;

/**
 * 2026 annual leave + extra rest days (Mamadienis) from the accountant's leave register
 * and accounting certificates; leave days get zero actual hours in work schedules.
 * Snapshots: database/data/atostogos/
 */
return new class extends Migration
{
    private const ANNUAL = 'Kasmetinės atostogos';

    private const PARENT_DAY = 'Tėvadienis / Mamadienis';

    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        $actorId = (int) User::query()->orderBy('id')->value('id');
        $types = LeaveRequestType::query()->whereIn('name', [self::ANNUAL, self::PARENT_DAY])->pluck('id', 'name');

        $deividasId = Employee::query()->where('name', 'Deividas')->where('surname', 'Arman')->value('id');
        if ($deividasId !== null) {
            LeaveRequest::query()
                ->where('employee_id', $deividasId)
                ->whereDate('date_from', '2026-08-07')
                ->whereDate('date_to', '2026-08-17')
                ->where('comment', 'test')
                ->delete();
        }

        $leaves = [
            ['Deividas', 'Arman', self::ANNUAL, '2026-06-02', '2026-06-21', 2709.70, '2026-06-01'],
            ['Deividas', 'Arman', self::ANNUAL, '2026-08-07', '2026-08-14', 1165.74, '2026-08-06'],
            ['Deividas', 'Arman', self::ANNUAL, '2026-10-12', '2026-10-14', 542.85, '2026-10-09'],
            ['Deividas', 'Arman', self::ANNUAL, '2026-11-16', '2026-11-18', 542.73, '2026-11-30'],
            ['Žaneta', 'Jocienė', self::ANNUAL, '2026-08-10', '2026-08-13', 940.52, '2026-08-06'],
            ['Žaneta', 'Jocienė', self::PARENT_DAY, '2026-08-14', '2026-08-14', 235.13, '2026-08-06'],
            ['Žaneta', 'Jocienė', self::PARENT_DAY, '2026-10-05', '2026-10-05', 228.27, '2026-10-04'],
            ['Žaneta', 'Jocienė', self::ANNUAL, '2026-10-06', '2026-10-06', 228.27, '2026-10-04'],
            ['Kristina', 'Arman', self::ANNUAL, '2026-08-07', '2026-08-14', 140.04, '2026-08-06'],
            ['Kristina', 'Arman', self::ANNUAL, '2026-11-16', '2026-11-18', 68.55, '2026-11-30'],
        ];

        foreach ($leaves as [$name, $surname, $type, $from, $to, $gross, $confirmedOn]) {
            $employee = Employee::query()->where('name', $name)->where('surname', $surname)->first();
            $typeId = $types[$type] ?? null;
            if ($employee === null || $typeId === null) {
                continue;
            }

            $leave = LeaveRequest::query()
                ->where('employee_id', $employee->getKey())
                ->where('leave_request_type_id', $typeId)
                ->whereDate('date_from', $from)
                ->whereDate('date_to', $to)
                ->first() ?? new LeaveRequest;
            $leave->fill([
                'employee_id' => $employee->getKey(),
                'leave_request_type_id' => $typeId,
                'date_from' => $from,
                'date_to' => $to,
                'comment' => $leave->comment ?: 'Importuota iš atostogų registro ir buhalterinės pažymos.',
                'payment_gross' => $gross,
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

        $dir = database_path('data/atostogos');
        $files = [
            'Darbuotoju atostogos.xlsx' => 'Darbuotojų atostogų registras (2026-12-14)',
            'Atostogos Deividas Arman.xlsx' => 'Atostogų buhalterinės pažymos 2026 — Deividas Arman',
            'Atostogos Zaneta Jociene.xlsx' => 'Atostogų buhalterinės pažymos 2026 — Žaneta Jocienė',
            'Atostogos Kristina Arman.xlsx' => 'Atostogų buhalterinės pažymos 2026 — Kristina Arman',
        ];
        foreach ($files as $file => $documentName) {
            if (is_file($dir.'/'.$file)) {
                LocalFileDocumentStore::store($dir.'/'.$file, self::ANNUAL, $documentName, '2026-12-14', $file);
            }
        }
    }

    public function down(): void
    {
        // Irreversible data import.
    }
};
