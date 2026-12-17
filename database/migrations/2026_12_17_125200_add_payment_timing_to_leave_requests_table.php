<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('leave_requests')) {
            return;
        }

        if (! Schema::hasColumn('leave_requests', 'payment_timing')) {
            Schema::table('leave_requests', function (Blueprint $table): void {
                $table->string('payment_timing', 32)
                    ->default('before_leave')
                    ->after('payment_gross');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('leave_requests')) {
            return;
        }

        if (Schema::hasColumn('leave_requests', 'payment_timing')) {
            Schema::table('leave_requests', function (Blueprint $table): void {
                $table->dropColumn('payment_timing');
            });
        }
    }
};
