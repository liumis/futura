<?php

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

        DB::table('leave_requests')
            ->where(function ($query): void {
                $query->where('payment_timing', 'before_leave')
                    ->orWhereNull('payment_timing');
            })
            ->update(['payment_timing' => 'with_salary']);

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE leave_requests MODIFY payment_timing VARCHAR(32) NOT NULL DEFAULT 'with_salary'");
        } elseif ($driver === 'pgsql') {
            DB::statement("ALTER TABLE leave_requests ALTER COLUMN payment_timing SET DEFAULT 'with_salary'");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('leave_requests') || ! Schema::hasColumn('leave_requests', 'payment_timing')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE leave_requests MODIFY payment_timing VARCHAR(32) NOT NULL DEFAULT 'before_leave'");
        } elseif ($driver === 'pgsql') {
            DB::statement("ALTER TABLE leave_requests ALTER COLUMN payment_timing SET DEFAULT 'before_leave'");
        }
    }
};
