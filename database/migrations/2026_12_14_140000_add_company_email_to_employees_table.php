<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employees') || Schema::hasColumn('employees', 'company_email')) {
            return;
        }

        Schema::table('employees', function (Blueprint $table): void {
            $table->string('company_email')->nullable()->after('email');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('employees', 'company_email')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->dropColumn('company_email');
            });
        }
    }
};
