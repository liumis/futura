<?php

use App\Services\DefaultPalletRollCapacity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('packages') && Schema::hasColumn('packages', 'items_on_palette')) {
            Schema::table('packages', function (Blueprint $table): void {
                $table->unsignedInteger('items_on_palette')->default(DefaultPalletRollCapacity::ROLLS_PER_PALLET)->change();
            });
        }

        app(DefaultPalletRollCapacity::class)->apply();
    }

    public function down(): void
    {
        if (Schema::hasTable('packages') && Schema::hasColumn('packages', 'items_on_palette')) {
            Schema::table('packages', function (Blueprint $table): void {
                $table->unsignedInteger('items_on_palette')->default(0)->change();
            });
        }
    }
};
