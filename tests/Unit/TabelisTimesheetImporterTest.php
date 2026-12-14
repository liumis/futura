<?php

namespace Tests\Unit;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\WorkSchedule;
use App\Services\TabelisTimesheetImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TabelisTimesheetImporterTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_october_actual_hours_with_leave_and_sick_days(): void
    {
        foreach ([['Deividas', 'Arman', 100], ['Žaneta', 'Jocienė', 100], ['Kristina', 'Arman', 25]] as [$name, $surname, $pct]) {
            Employee::query()->create([
                'name' => $name,
                'surname' => $surname,
                'status' => EmployeeStatus::Active,
                'working_time_percentage' => $pct,
            ]);
        }

        $result = TabelisTimesheetImporter::import(database_path('data/tabelis/Tabelis 2026 10.xlsm'), storeDocument: false);

        $this->assertSame([2026, 10], [$result['year'], $result['month']]);
        $this->assertSame([], $result['unmatched']);

        $actual = collect($result['employees'])->mapWithKeys(fn (array $row): array => [$row['name'] => $row['actual_hours']]);
        $this->assertEqualsWithDelta(152.0, $actual['Deividas Arman'], 0.001);
        $this->assertEqualsWithDelta(160.0, $actual['Žaneta Jocienė'], 0.001);
        $this->assertEqualsWithDelta(32.0, $actual['Kristina Arman'], 0.001);

        $kristina = Employee::query()->where('name', 'Kristina')->firstOrFail();
        $summary = WorkSchedule::monthSummaryForEmployee((int) $kristina->getKey(), 2026, 10);
        $this->assertEqualsWithDelta(44.0, $summary['planned_hours'], 0.001);
        $this->assertEqualsWithDelta(32.0, $summary['actual_hours'], 0.001);
    }

    public function test_september_and_november_files_parse_to_sheet_totals(): void
    {
        foreach ([['Deividas', 'Arman'], ['Žaneta', 'Jocienė'], ['Kristina', 'Arman']] as [$name, $surname]) {
            Employee::query()->create(['name' => $name, 'surname' => $surname, 'status' => EmployeeStatus::Active]);
        }

        $expected = [
            '09' => ['Deividas Arman' => 176.0, 'Žaneta Jocienė' => 176.0, 'Kristina Arman' => 44.0],
            '11' => ['Deividas Arman' => 136.0, 'Žaneta Jocienė' => 160.0, 'Kristina Arman' => 34.0],
        ];

        foreach ($expected as $month => $hours) {
            [$parsed] = TabelisTimesheetImporter::parseFile(database_path('data/tabelis/Tabelis 2026 '.$month.'.xlsm'), 2026, (int) $month);
            foreach ($parsed as $row) {
                $actual = collect($row['entries'])->sum(fn (array $e): float => (float) $e['actual_hours']);
                $this->assertEqualsWithDelta($hours[$row['employee']->fullName()], $actual, 0.001, $month.' '.$row['employee']->fullName());
            }
            $this->assertCount(3, $parsed);
        }
    }
}
