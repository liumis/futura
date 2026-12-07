<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const EMPLOYEE_NAME = 'Deividas';

    private const EMPLOYEE_SURNAME = 'Arman';

    private const TYPE_NAME = 'Darbas poilsio dieną';

    private const DATE = '2026-08-13';

    private const HOURS = '4.00';

    public function up(): void
    {
        if (! Schema::hasTable('overtime_requests') || ! Schema::hasTable('employees') || ! Schema::hasTable('overtime_request_types')) {
            return;
        }

        $ids = $this->matchingIds();

        if ($ids === []) {
            return;
        }

        if (Schema::hasTable('overtime_request_approvers')) {
            DB::table('overtime_request_approvers')
                ->whereIn('overtime_request_id', $ids)
                ->delete();
        }

        DB::table('overtime_requests')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        if (! Schema::hasTable('overtime_requests') || ! Schema::hasTable('employees') || ! Schema::hasTable('overtime_request_types')) {
            return;
        }

        if ($this->matchingIds() !== []) {
            return;
        }

        $employeeId = DB::table('employees')
            ->where('name', self::EMPLOYEE_NAME)
            ->where('surname', self::EMPLOYEE_SURNAME)
            ->value('id');

        $typeId = DB::table('overtime_request_types')
            ->where('name', self::TYPE_NAME)
            ->value('id');

        if ($employeeId === null || $typeId === null) {
            return;
        }

        $confirmedBy = Schema::hasTable('users')
            ? DB::table('users')->where('name', 'Liudas')->value('id')
            : null;

        $now = now();

        DB::table('overtime_requests')->insert([
            'employee_id' => $employeeId,
            'date' => self::DATE,
            'hours' => self::HOURS,
            'overtime_request_type_id' => $typeId,
            'comment' => null,
            'status' => 'confirmed',
            'confirmed_by' => $confirmedBy,
            'confirmed_at' => '2026-08-16 11:13:36',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return list<int>
     */
    private function matchingIds(): array
    {
        return DB::table('overtime_requests as r')
            ->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->join('overtime_request_types as t', 't.id', '=', 'r.overtime_request_type_id')
            ->where('e.name', self::EMPLOYEE_NAME)
            ->where('e.surname', self::EMPLOYEE_SURNAME)
            ->where('t.name', self::TYPE_NAME)
            ->whereDate('r.date', self::DATE)
            ->where('r.hours', self::HOURS)
            ->pluck('r.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
};
