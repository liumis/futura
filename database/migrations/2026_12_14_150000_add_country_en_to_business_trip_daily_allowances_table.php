<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('business_trip_daily_allowances')) {
            return;
        }

        if (! Schema::hasColumn('business_trip_daily_allowances', 'country_en')) {
            Schema::table('business_trip_daily_allowances', function (Blueprint $table): void {
                $table->string('country_en')->nullable()->after('country');
            });
        }

        /** @var array<string, string> $names */
        $names = require database_path('data/business_trip_daily_allowances_en.php');

        foreach ($names as $lt => $en) {
            DB::table('business_trip_daily_allowances')
                ->where('country', $lt)
                ->whereNull('country_en')
                ->update(['country_en' => $en]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('business_trip_daily_allowances', 'country_en')) {
            Schema::table('business_trip_daily_allowances', function (Blueprint $table): void {
                $table->dropColumn('country_en');
            });
        }
    }
};
