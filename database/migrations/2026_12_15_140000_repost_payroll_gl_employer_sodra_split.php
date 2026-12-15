<?php

use App\Models\User;
use App\Services\PayrollLedgerPoster;
use Illuminate\Database\Migrations\Migration;

/**
 * Accountant books gross on 6304 and employer Sodra on 63041 (1.77%) and 63042 (2.49%).
 * Rebuild payroll GL entries so already posted months use that split.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        PayrollLedgerPoster::recalculateFrom('2026-04-01');
    }

    public function down(): void
    {
        // Repost only; the previous single-line 6304 shape is not restored.
    }
};
