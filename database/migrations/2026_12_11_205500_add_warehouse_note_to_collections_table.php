<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('collections', 'warehouse_note')) {
            return;
        }

        Schema::table('collections', function (Blueprint $table): void {
            $table->text('warehouse_note')->nullable()->after('country_of_origin');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('collections', 'warehouse_note')) {
            return;
        }

        Schema::table('collections', function (Blueprint $table): void {
            $table->dropColumn('warehouse_note');
        });
    }
};
