<?php

use App\Models\SharepointSetting;
use App\Models\User;
use App\Services\TabelisTimesheetImporter;
use Illuminate\Database\Migrations\Migration;

/**
 * Actual worked days/hours (annual leave, sick leave, trips) for Sep–Nov 2026
 * from the accountant's Tabelis, plus the source files in Documents.
 * Snapshots: database/data/tabelis/Tabelis 2026 {09,10,11}.xlsm
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        $storeDocuments = SharepointSetting::instance()->isReady();

        foreach (['09', '10', '11'] as $month) {
            $path = database_path('data/tabelis/Tabelis 2026 '.$month.'.xlsm');
            if (is_file($path)) {
                TabelisTimesheetImporter::import($path, $storeDocuments);
            }
        }
    }

    public function down(): void
    {
        // Irreversible data import.
    }
};
