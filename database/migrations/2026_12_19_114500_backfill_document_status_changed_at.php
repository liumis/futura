<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documents') || ! Schema::hasColumn('documents', 'status_changed_at')) {
            return;
        }

        DB::table('documents')
            ->whereNull('status_changed_at')
            ->update([
                'status_changed_at' => DB::raw('COALESCE(approval_date, updated_at, created_at)'),
            ]);
    }

    public function down(): void
    {
        // Dates filled from existing document timestamps are kept.
    }
};
