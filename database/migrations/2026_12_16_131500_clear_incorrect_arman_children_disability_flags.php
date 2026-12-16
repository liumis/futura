<?php

use App\Models\Employee;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deividas/Kristina Arman's children were flagged has_disability by mistake,
 * which made DK 138(3) show 2 parental days/month instead of 1 (2 kids, no disability).
 */
return new class extends Migration
{
    public function up(): void
    {
        $employeeIds = Employee::query()
            ->where('surname', 'Arman')
            ->whereIn('name', ['Deividas', 'Kristina'])
            ->pluck('id');

        if ($employeeIds->isEmpty()) {
            return;
        }

        DB::table('employee_children')
            ->whereIn('employee_id', $employeeIds)
            ->where('has_disability', true)
            ->update([
                'has_disability' => false,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Incorrect disability flags are not restored.
    }
};
