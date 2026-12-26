<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reservation_items') || Schema::hasColumn('reservation_items', 'held_amount')) {
            return;
        }

        Schema::table('reservation_items', function (Blueprint $table): void {
            $table->unsignedInteger('held_amount')->default(0)->after('amount');
        });

        DB::statement("UPDATE reservation_items SET held_amount = amount WHERE reservation_id IN (SELECT id FROM reservations WHERE status = 'ready')");
    }

    public function down(): void
    {
        if (Schema::hasTable('reservation_items') && Schema::hasColumn('reservation_items', 'held_amount')) {
            Schema::table('reservation_items', function (Blueprint $table): void {
                $table->dropColumn('held_amount');
            });
        }
    }
};
