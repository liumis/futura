<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_monthly_payments')) {
            return;
        }

        Schema::table('employee_monthly_payments', function (Blueprint $table): void {
            if (! Schema::hasColumn('employee_monthly_payments', 'payslip_en_document_id')) {
                $table->foreignId('payslip_en_document_id')
                    ->nullable()
                    ->after('payslip_document_id')
                    ->constrained('documents')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('employee_monthly_payments', 'payslip_sent_at')) {
                $table->timestamp('payslip_sent_at')->nullable();
            }
            if (! Schema::hasColumn('employee_monthly_payments', 'payslip_sent_to')) {
                $table->string('payslip_sent_to')->nullable();
            }
            if (! Schema::hasColumn('employee_monthly_payments', 'payslip_send_status')) {
                $table->string('payslip_send_status', 32)->nullable();
            }
            if (! Schema::hasColumn('employee_monthly_payments', 'payslip_send_error')) {
                $table->text('payslip_send_error')->nullable();
            }
            if (! Schema::hasColumn('employee_monthly_payments', 'payslip_sent_by')) {
                $table->foreignId('payslip_sent_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('employee_monthly_payments')) {
            return;
        }

        Schema::table('employee_monthly_payments', function (Blueprint $table): void {
            if (Schema::hasColumn('employee_monthly_payments', 'payslip_en_document_id')) {
                $table->dropConstrainedForeignId('payslip_en_document_id');
            }
            if (Schema::hasColumn('employee_monthly_payments', 'payslip_sent_by')) {
                $table->dropConstrainedForeignId('payslip_sent_by');
            }
            $table->dropColumn(array_values(array_filter(
                ['payslip_sent_at', 'payslip_sent_to', 'payslip_send_status', 'payslip_send_error'],
                fn (string $column): bool => Schema::hasColumn('employee_monthly_payments', $column),
            )));
        });
    }
};
