<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('cargos', 'tracking_number')) {
            return;
        }

        Schema::table('cargos', function (Blueprint $table): void {
            $table->string('tracking_number', 255)->nullable()->after('tracking');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('cargos', 'tracking_number')) {
            return;
        }

        Schema::table('cargos', function (Blueprint $table): void {
            $table->dropColumn('tracking_number');
        });
    }
};
