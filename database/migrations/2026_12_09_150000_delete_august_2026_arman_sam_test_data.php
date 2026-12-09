<?php

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\EmployeeMonthlyPayment;
use App\Services\Gpm313ReportBuilder;
use App\Services\SamReportDocumentGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->deleteArmanAugustPayments();
        $this->deleteAugustSamDocuments();
    }

    public function down(): void
    {
        // Irreversible cleanup of August 2026 Arman test payroll + SAM PDF.
    }

    private function deleteArmanAugustPayments(): void
    {
        if (! Schema::hasTable('employee_monthly_payments') || ! Schema::hasTable('employees')) {
            return;
        }

        $employeeIds = DB::table('employees')
            ->where('surname', 'Arman')
            ->whereIn('name', ['Deividas', 'Deivydas', 'Kristina'])
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($employeeIds === []) {
            return;
        }

        $period = Gpm313ReportBuilder::period(2026, 8);

        $ids = EmployeeMonthlyPayment::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('payment_date', '>=', $period['from']->copy()->subMonthNoOverflow()->startOfMonth()->toDateString())
            ->whereDate('payment_date', '<=', $period['until']->toDateString())
            ->whereIn('status', ['open', 'payed'])
            ->get()
            ->filter(function (EmployeeMonthlyPayment $payment) use ($period): bool {
                $reportDate = Gpm313ReportBuilder::salaryReportDate($payment);

                return $reportDate !== null
                    && $reportDate->betweenIncluded($period['from'], $period['until']);
            })
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($ids === []) {
            return;
        }

        if (Schema::hasTable('bank_statement_transactions')
            && Schema::hasColumn('bank_statement_transactions', 'employee_monthly_payment_id')) {
            DB::table('bank_statement_transactions')
                ->whereIn('employee_monthly_payment_id', $ids)
                ->update(['employee_monthly_payment_id' => null]);
        }

        DB::table('employee_monthly_payments')->whereIn('id', $ids)->delete();
    }

    private function deleteAugustSamDocuments(): void
    {
        if (! Schema::hasTable('documents') || ! Schema::hasTable('document_types')) {
            return;
        }

        $typeId = DocumentType::query()
            ->where('name', SamReportDocumentGenerator::DOCUMENT_TYPE_NAME)
            ->value('id');

        if ($typeId === null) {
            return;
        }

        $periodEnd = Carbon::parse('2026-08-31')->toDateString();

        Document::query()
            ->where('document_type_id', $typeId)
            ->where(function ($query) use ($periodEnd): void {
                $query->whereDate('document_date', $periodEnd)
                    ->orWhere('name', 'like', '%2026 rugpjūtis%')
                    ->orWhere('name', 'like', '%2026-08%');
            })
            ->get()
            ->each(function (Document $document): void {
                $document->delete();
            });
    }
};
