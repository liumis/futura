<?php

use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Services\AnnualLeaveBalance;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_contracts')) {
            return;
        }

        Schema::table('employee_contracts', function (Blueprint $table): void {
            if (! Schema::hasColumn('employee_contracts', 'annual_leave_accrued_days')) {
                $table->decimal('annual_leave_accrued_days', 8, 2)->nullable()->after('termination_reason');
            }
            if (! Schema::hasColumn('employee_contracts', 'annual_leave_used_days')) {
                $table->decimal('annual_leave_used_days', 8, 2)->nullable()->after('annual_leave_accrued_days');
            }
            if (! Schema::hasColumn('employee_contracts', 'unused_annual_leave_days')) {
                $table->decimal('unused_annual_leave_days', 8, 2)->nullable()->after('annual_leave_used_days');
            }
        });

        if (app()->environment('testing')) {
            return;
        }

        EmployeeContract::query()
            ->whereNotNull('termination_date')
            ->with('employee')
            ->orderBy('id')
            ->each(function (EmployeeContract $contract): void {
                $employee = $contract->employee;
                if (! $employee instanceof Employee || $contract->termination_date === null) {
                    return;
                }

                $snapshot = AnnualLeaveBalance::unusedAtTermination($employee, $contract->termination_date);
                if (! $snapshot['ok']) {
                    return;
                }

                $contract->forceFill([
                    'annual_leave_accrued_days' => $snapshot['accrued_days'],
                    'annual_leave_used_days' => $snapshot['used_days'],
                    'unused_annual_leave_days' => $snapshot['unused_days'],
                ])->save();
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('employee_contracts')) {
            return;
        }

        Schema::table('employee_contracts', function (Blueprint $table): void {
            foreach (['unused_annual_leave_days', 'annual_leave_used_days', 'annual_leave_accrued_days'] as $column) {
                if (Schema::hasColumn('employee_contracts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
