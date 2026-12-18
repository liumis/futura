<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_contracts', function (Blueprint $table): void {
            $table->decimal('income_in_kind_monthly', 12, 2)->nullable()->after('default_bonus');
            $table->string('income_in_kind_label', 120)->nullable()->after('income_in_kind_monthly');
        });

        Schema::table('employee_monthly_payments', function (Blueprint $table): void {
            $table->decimal('income_in_kind_monthly', 12, 2)->nullable()->after('bonus_payment');
            $table->decimal('income_in_kind_one_time', 12, 2)->nullable()->after('income_in_kind_monthly');
        });
    }

    public function down(): void
    {
        Schema::table('employee_contracts', function (Blueprint $table): void {
            $table->dropColumn(['income_in_kind_monthly', 'income_in_kind_label']);
        });

        Schema::table('employee_monthly_payments', function (Blueprint $table): void {
            $table->dropColumn(['income_in_kind_monthly', 'income_in_kind_one_time']);
        });
    }
};
