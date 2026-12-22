<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_ip_bans') || Schema::hasColumn('login_ip_bans', 'attempt_window_started_at')) {
            return;
        }

        Schema::table('login_ip_bans', function (Blueprint $table): void {
            $table->timestamp('attempt_window_started_at')->nullable()->after('failed_attempts');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('login_ip_bans') || ! Schema::hasColumn('login_ip_bans', 'attempt_window_started_at')) {
            return;
        }

        Schema::table('login_ip_bans', function (Blueprint $table): void {
            $table->dropColumn('attempt_window_started_at');
        });
    }
};
