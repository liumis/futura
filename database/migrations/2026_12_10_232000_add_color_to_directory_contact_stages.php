<?php

use App\Models\DirectoryContactStage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('directory_contact_stages')) {
            return;
        }

        if (! Schema::hasColumn('directory_contact_stages', 'color')) {
            Schema::table('directory_contact_stages', function (Blueprint $table): void {
                $table->string('color', 7)->nullable()->after('name');
            });
        }

        DirectoryContactStage::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->each(function (DirectoryContactStage $stage, int $index): void {
                if (filled($stage->color)) {
                    return;
                }

                $stage->forceFill([
                    'color' => DirectoryContactStage::defaultColorForName($stage->name, $index),
                ])->saveQuietly();
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('directory_contact_stages') || ! Schema::hasColumn('directory_contact_stages', 'color')) {
            return;
        }

        Schema::table('directory_contact_stages', function (Blueprint $table): void {
            $table->dropColumn('color');
        });
    }
};
