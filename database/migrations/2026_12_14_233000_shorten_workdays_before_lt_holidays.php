<?php

use App\Services\WorkScheduleGenerator;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * A working day whose next day is an LT public holiday is one hour shorter.
     */
    public function up(): void
    {
        WorkScheduleGenerator::shortenStoredDaysBeforeHolidays();
    }

    public function down(): void
    {
        // The previous full-day length is not stored separately.
    }
};
