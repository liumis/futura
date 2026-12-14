<?php

use App\Enums\EmployeeMonthlyPaymentStatus;
use App\Models\EmployeeMonthlyPayment;
use App\Models\User;
use App\Services\DuPayrollJournalExcelImporter;
use App\Services\LocalFileDocumentStore;
use App\Services\PayrollAccrualJournalDocumentGenerator;
use App\Services\PayrollLedgerPoster;
use Illuminate\Database\Migrations\Migration;

/**
 * Sep–Nov 2026 payroll from the accountant's DU journals (LT) + Salary sheets (EN),
 * posted to the payroll GL. November salaries were not yet in bank statements.
 * Snapshots: database/data/du/
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        $dir = database_path('data/du');
        $typeName = PayrollAccrualJournalDocumentGenerator::DOCUMENT_TYPE_NAME;

        foreach (['09', '10', '11'] as $month) {
            $du = $dir.'/DU 2026 '.$month.' Futura Textiles Europe UAB.xlsx';
            $salary = $dir.'/Salary 2026 '.$month.' UAB Futura Textiles Europe.xlsx';
            if (! is_file($du)) {
                continue;
            }

            $result = DuPayrollJournalExcelImporter::import($du);

            if ($month === '11') {
                $result['payments']->each(fn (EmployeeMonthlyPayment $payment) => $payment->forceFill([
                    'status' => EmployeeMonthlyPaymentStatus::Open,
                    'is_paid' => false,
                    'paid_at' => null,
                ])->save());
            }

            PayrollLedgerPoster::postMonth(2026, (int) $month);

            $date = now()->setDate(2026, (int) $month, 1)->endOfMonth()->toDateString();
            LocalFileDocumentStore::store($du, $typeName, 'DU žiniaraštis 2026-'.$month.' (Excel, LT)', $date, basename($du));
            if (is_file($salary)) {
                LocalFileDocumentStore::store($salary, $typeName, 'Payroll accrual sheet 2026-'.$month.' (Excel, EN)', $date, basename($salary));
            }
        }
    }

    public function down(): void
    {
        // Irreversible data import.
    }
};
