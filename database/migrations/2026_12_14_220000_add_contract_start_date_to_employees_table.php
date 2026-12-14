<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employees') || Schema::hasColumn('employees', 'contract_start_date')) {
            return;
        }

        Schema::table('employees', function (Blueprint $table): void {
            $table->date('contract_start_date')->nullable()->after('contract_signed_date');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('employees', 'contract_start_date')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->dropColumn('contract_start_date');
            });
        }
    }
};
