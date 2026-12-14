<?php

use App\Models\User;
use App\Services\LocalFileDocumentStore;
use Illuminate\Database\Migrations\Migration;

/**
 * Stores the permanent work schedules workbook in Documents (SharePoint).
 * Snapshot: database/data/nuolatiniai-darbo-grafikai-futura.xlsx
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        $file = database_path('data/nuolatiniai-darbo-grafikai-futura.xlsx');
        if (! is_file($file)) {
            return;
        }

        LocalFileDocumentStore::store(
            $file,
            'Darbo grafikas',
            'Nuolatiniai darbo grafikai — Futura',
            '2026-12-14',
            'Nuolatiniai_darbo_grafikai_Futura.xlsx',
        );
    }

    public function down(): void
    {
        // Keep the stored document.
    }
};
