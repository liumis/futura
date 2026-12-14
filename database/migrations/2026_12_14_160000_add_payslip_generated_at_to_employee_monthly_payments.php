<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_monthly_payments')) {
            return;
        }

        Schema::table('employee_monthly_payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('employee_monthly_payments', 'payslip_generated_at')) {
                $table->timestamp('payslip_generated_at')->nullable()->after('payslip_en_document_id');
            }
        });

        if (! Schema::hasTable('documents') || ! Schema::hasColumn('employee_monthly_payments', 'payslip_generated_at')) {
            return;
        }

        DB::statement('
            UPDATE employee_monthly_payments
            SET payslip_generated_at = (
                SELECT documents.updated_at
                FROM documents
                WHERE documents.id = employee_monthly_payments.payslip_document_id
            )
            WHERE payslip_generated_at IS NULL
              AND payslip_document_id IS NOT NULL
        ');
    }

    public function down(): void
    {
        if (! Schema::hasTable('employee_monthly_payments')) {
            return;
        }

        if (Schema::hasColumn('employee_monthly_payments', 'payslip_generated_at')) {
            Schema::table('employee_monthly_payments', function (Blueprint $table): void {
                $table->dropColumn('payslip_generated_at');
            });
        }
    }
};
