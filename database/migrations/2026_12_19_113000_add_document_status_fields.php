<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documents')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table): void {
            if (! Schema::hasColumn('documents', 'status')) {
                $table->string('status', 32)->default('new')->after('signature_mark');
            }

            if (! Schema::hasColumn('documents', 'status_changed_at')) {
                $table->timestamp('status_changed_at')->nullable()->after('status');
            }

            if (! Schema::hasColumn('documents', 'approving_persons')) {
                $table->string('approving_persons', 500)->nullable()->after('status_changed_at');
            }
        });

        if (! Schema::hasColumn('documents', 'status')) {
            return;
        }

        DB::table('documents')->where('flag_approved', true)->update([
            'status' => 'approved',
            'status_changed_at' => DB::raw('COALESCE(approval_date, updated_at, created_at)'),
        ]);

        DB::table('documents')
            ->where('flag_approved', false)
            ->where('signature_mark', 'electronic')
            ->update([
                'status' => 'signed',
                'status_changed_at' => DB::raw('COALESCE(updated_at, created_at)'),
            ]);

        DB::table('documents')
            ->where('flag_approved', false)
            ->where('signature_mark', 'physical')
            ->update([
                'status' => 'paper_signed',
                'status_changed_at' => DB::raw('COALESCE(updated_at, created_at)'),
            ]);

        DB::table('documents')
            ->where(function ($query): void {
                $query->whereNull('status')->orWhere('status', '');
            })
            ->update([
                'status' => 'new',
                'status_changed_at' => DB::raw('COALESCE(updated_at, created_at)'),
            ]);

        DB::table('documents')
            ->whereNull('status_changed_at')
            ->update([
                'status_changed_at' => DB::raw('COALESCE(approval_date, updated_at, created_at)'),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('documents')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table): void {
            foreach (['approving_persons', 'status_changed_at', 'status'] as $column) {
                if (Schema::hasColumn('documents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
