<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'password_changed_at')) {
                $table->timestamp('password_changed_at')->nullable()->after('password');
            }

            if (! Schema::hasColumn('users', 'last_login_at')) {
                $table->timestamp('last_login_at')->nullable()->after('password_changed_at');
            }
        });

        if (! Schema::hasTable('activity_logs') || ! Schema::hasColumn('users', 'last_login_at')) {
            return;
        }

        $logins = DB::table('activity_logs')
            ->select('user_id', DB::raw('MAX(created_at) as last_login_at'))
            ->where('event_key', 'auth.login')
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->get();

        foreach ($logins as $login) {
            DB::table('users')
                ->where('id', $login->user_id)
                ->whereNull('last_login_at')
                ->update(['last_login_at' => $login->last_login_at]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('users', 'last_login_at') ? 'last_login_at' : null,
                Schema::hasColumn('users', 'password_changed_at') ? 'password_changed_at' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
