<?php

use App\Models\User;
use App\Services\EmployeeRequestImporter;
use Illuminate\Database\Migrations\Migration;

/**
 * Hiring, salary-payment and NPD requests, plus the 2026-05-20 staffing list.
 * Snapshots: database/data/prasymai/
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        EmployeeRequestImporter::import();
    }

    public function down(): void
    {
        // Documents already stored on SharePoint are left in place.
    }
};
