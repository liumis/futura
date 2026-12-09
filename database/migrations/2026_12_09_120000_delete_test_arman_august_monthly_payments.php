<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Test payroll rows on GPM313 (August 2026) for Arman — duplicate/demo payments.
     *
     * @var list<array{names: list<string>, surname: string, date: string, gross: string, gpm: string}>
     */
    private const ROWS = [
        [
            'names' => ['Deividas', 'Deivydas'],
            'surname' => 'Arman',
            'date' => '2026-08-20',
            'gross' => '2000.00',
            'gpm' => '333.61',
        ],
        [
            'names' => ['Kristina'],
            'surname' => 'Arman',
            'date' => '2026-08-20',
            'gross' => '1000.00',
            'gpm' => '50.60',
        ],
        [
            'names' => ['Deividas', 'Deivydas'],
            'surname' => 'Arman',
            'date' => '2026-08-22',
            'gross' => '3000.00',
            'gpm' => '600.00',
        ],
        [
            'names' => ['Kristina'],
            'surname' => 'Arman',
            'date' => '2026-08-22',
            'gross' => '2000.00',
            'gpm' => '333.61',
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('employee_monthly_payments') || ! Schema::hasTable('employees')) {
            return;
        }

        $ids = $this->matchingIds();

        if ($ids === []) {
            return;
        }

        if (Schema::hasTable('bank_statement_transactions')
            && Schema::hasColumn('bank_statement_transactions', 'employee_monthly_payment_id')) {
            DB::table('bank_statement_transactions')
                ->whereIn('employee_monthly_payment_id', $ids)
                ->update(['employee_monthly_payment_id' => null]);
        }

        DB::table('employee_monthly_payments')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        // Irreversible cleanup of test payroll rows.
    }

    /**
     * @return list<int>
     */
    private function matchingIds(): array
    {
        $ids = [];

        foreach (self::ROWS as $row) {
            $employeeId = DB::table('employees')
                ->where('surname', $row['surname'])
                ->whereIn('name', $row['names'])
                ->value('id');

            if ($employeeId === null) {
                continue;
            }

            $found = DB::table('employee_monthly_payments')
                ->where('employee_id', $employeeId)
                ->whereDate('payment_date', $row['date'])
                ->where('gross_amount', $row['gross'])
                ->where('gpm_amount', $row['gpm'])
                ->whereIn('status', ['payed', 'open'])
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            foreach ($found as $id) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }
};
