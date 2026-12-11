<?php

namespace App\Console\Commands;

use App\Services\WorkScheduleAutoFiller;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class BackfillWorkSchedulesCommand extends Command
{
    protected $signature = 'work-schedules:backfill
        {--from=2026-04-01 : First month to fill (Y-m-d)}
        {--to= : Last month to fill (Y-m-d), default today}
        {--employee= : Optional employee id}
        {--dry-run : Show what would be filled without writing}';

    protected $description = 'Auto-fill work schedules from employee rules (empty days only; holidays stay non-working)';

    public function handle(): int
    {
        $from = Carbon::parse((string) $this->option('from'))->startOfMonth();
        $to = filled($this->option('to'))
            ? Carbon::parse((string) $this->option('to'))->startOfMonth()
            : now()->startOfMonth();
        $employeeOption = $this->option('employee');
        $employeeIds = filled($employeeOption) ? [(int) $employeeOption] : null;

        if ($this->option('dry-run')) {
            $months = WorkScheduleAutoFiller::monthRange($from, $to);
            $this->info(sprintf(
                'Dry run: %d month(s) from %s to %s%s',
                $months->count(),
                $from->toDateString(),
                $to->toDateString(),
                $employeeIds !== null ? ' for employee #'.$employeeIds[0] : ' for all active employees',
            ));

            foreach ($months as $month) {
                $this->line(' - '.$month['label']);
            }

            return self::SUCCESS;
        }

        $stats = WorkScheduleAutoFiller::backfill($from, $to, $employeeIds, onlyEmptyDays: true);

        $this->info(sprintf(
            'Filled %d employee(s): %d schedule(s) created, %d day(s) added across %d month(s).',
            $stats['employees'],
            $stats['schedules_created'],
            $stats['entries_created'],
            $stats['months_touched'],
        ));

        return self::SUCCESS;
    }
}
