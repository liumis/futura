<?php

use App\Services\WorkScheduleGenerator;
use App\Support\LtOfficialHolidays;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Vėlinės and Easter Sunday belong in the holiday list.
     * Existing timetables keep a public holiday as a working day if the row was filled earlier.
     */
    public function up(): void
    {
        if (Schema::hasTable('lt_holidays')) {
            LtOfficialHolidays::seed();
        }

        WorkScheduleGenerator::clearStoredHolidayWorkDays();
    }

    public function down(): void
    {
        // Cleared holiday hours are not stored separately.
    }
};
