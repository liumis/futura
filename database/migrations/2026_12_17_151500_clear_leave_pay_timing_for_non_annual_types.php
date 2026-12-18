<?php

use App\Services\AnnualLeaveBalance;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('leave_requests') || ! Schema::hasColumn('leave_requests', 'payment_timing')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE leave_requests MODIFY payment_timing VARCHAR(32) NULL');
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE leave_requests ALTER COLUMN payment_timing DROP NOT NULL');
        }

        if (! Schema::hasTable('leave_request_types')) {
            return;
        }

        $annualTypeIds = DB::table('leave_request_types')
            ->where(function ($query): void {
                $query->where('name', AnnualLeaveBalance::TYPE_NAME)
                    ->orWhere('timesheet_code', 'A');
            })
            ->pluck('id')
            ->all();

        if ($annualTypeIds === []) {
            DB::table('leave_requests')->update(['payment_timing' => null]);

            return;
        }

        DB::table('leave_requests')
            ->where(function ($query) use ($annualTypeIds): void {
                $query->whereNotIn('leave_request_type_id', $annualTypeIds)
                    ->orWhereNull('leave_request_type_id');
            })
            ->update(['payment_timing' => null]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('leave_requests') || ! Schema::hasColumn('leave_requests', 'payment_timing')) {
            return;
        }

        DB::table('leave_requests')
            ->whereNull('payment_timing')
            ->update(['payment_timing' => 'with_salary']);

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE leave_requests MODIFY payment_timing VARCHAR(32) NOT NULL DEFAULT 'with_salary'");
        } elseif ($driver === 'pgsql') {
            DB::statement("ALTER TABLE leave_requests ALTER COLUMN payment_timing SET DEFAULT 'with_salary'");
            DB::statement('ALTER TABLE leave_requests ALTER COLUMN payment_timing SET NOT NULL');
        }
    }
};
