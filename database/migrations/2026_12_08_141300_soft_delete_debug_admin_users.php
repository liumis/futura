<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Local/debug admin accounts that should not appear in Users.
     *
     * @var list<string>
     */
    private const EMAILS = [
        'white-screen-test@example.com',
        'edit158-test@example.com',
        'dc-debug@example.com',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        $query = DB::table('users')->whereIn('email', self::EMAILS);

        if (Schema::hasColumn('users', 'deleted_at')) {
            $query->whereNull('deleted_at')->update([
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        $ids = $query->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        if ($ids === []) {
            return;
        }

        if (Schema::hasTable('model_has_roles')) {
            DB::table('model_has_roles')
                ->where('model_type', 'App\\Models\\User')
                ->whereIn('model_id', $ids)
                ->delete();
        }

        DB::table('users')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'deleted_at')) {
            return;
        }

        DB::table('users')
            ->whereIn('email', self::EMAILS)
            ->whereNotNull('deleted_at')
            ->update([
                'deleted_at' => null,
                'updated_at' => now(),
            ]);
    }
};
