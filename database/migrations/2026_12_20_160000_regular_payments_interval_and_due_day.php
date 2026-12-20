<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('regular_payments')) {
            return;
        }

        Schema::table('regular_payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('regular_payments', 'interval_months')) {
                $table->unsignedTinyInteger('interval_months')->default(1)->after('name');
            }

            if (! Schema::hasColumn('regular_payments', 'due_day')) {
                $table->unsignedTinyInteger('due_day')->nullable()->after('interval_months');
            }
        });

        if (Schema::hasColumn('regular_payments', 'periodicity')) {
            DB::table('regular_payments')
                ->where('periodicity', 'yearly')
                ->update(['interval_months' => 12]);

            DB::table('regular_payments')
                ->where(function ($query): void {
                    $query->whereNull('periodicity')
                        ->orWhere('periodicity', '!=', 'yearly');
                })
                ->where(function ($query): void {
                    $query->whereNull('interval_months')
                        ->orWhere('interval_months', '<', 1);
                })
                ->update(['interval_months' => 1]);
        }

        if (Schema::hasColumn('regular_payments', 'starts_on')) {
            foreach (DB::table('regular_payments')->whereNull('due_day')->get(['id', 'starts_on']) as $row) {
                $day = 1;
                if (is_string($row->starts_on) && preg_match('/^\d{4}-\d{2}-(\d{2})/', $row->starts_on, $matches) === 1) {
                    $day = max(1, min(31, (int) $matches[1]));
                }

                DB::table('regular_payments')->where('id', $row->id)->update(['due_day' => $day]);
            }
        }

        Schema::table('regular_payments', function (Blueprint $table): void {
            if (Schema::hasColumn('regular_payments', 'payee')) {
                $table->dropColumn('payee');
            }

            if (Schema::hasColumn('regular_payments', 'periodicity')) {
                $table->dropColumn('periodicity');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('regular_payments')) {
            return;
        }

        Schema::table('regular_payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('regular_payments', 'payee')) {
                $table->string('payee')->nullable()->after('name');
            }

            if (! Schema::hasColumn('regular_payments', 'periodicity')) {
                $table->string('periodicity', 16)->default('monthly')->after('payee');
            }
        });

        if (Schema::hasColumn('regular_payments', 'interval_months')) {
            DB::table('regular_payments')
                ->where('interval_months', '>=', 12)
                ->update(['periodicity' => 'yearly']);

            DB::table('regular_payments')
                ->where('interval_months', '<', 12)
                ->update(['periodicity' => 'monthly']);
        }

        Schema::table('regular_payments', function (Blueprint $table): void {
            if (Schema::hasColumn('regular_payments', 'due_day')) {
                $table->dropColumn('due_day');
            }

            if (Schema::hasColumn('regular_payments', 'interval_months')) {
                $table->dropColumn('interval_months');
            }
        });
    }
};
