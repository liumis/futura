<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Concerns\HasReportMonthQuickFilter;
use App\Filament\Admin\Resources\Payments\PaymentResource;
use App\Filament\Admin\Support\ReportListLinks;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\ActivityLogger;
use App\Services\LatePaymentsReportBuilder;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Livewire\Attributes\Renderless;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class ReportsLatePayments extends Page implements HasForms
{
    use HasReportMonthQuickFilter;
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-circle';

    protected static ?string $navigationLabel = 'Late payments';

    protected static ?string $title = 'Late payments';

    protected static string|UnitEnum|null $navigationGroup = 'Finances';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.admin.pages.reports-late-payments';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'from' => now()->subMonths(11)->startOfMonth()->toDateString(),
            'until' => now()->endOfMonth()->toDateString(),
            'month' => null,
            'source' => LatePaymentsReportBuilder::SOURCE_ALL,
            'status' => LatePaymentsReportBuilder::STATUS_OUTSTANDING,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                ...$this->reportMonthRangeFilters(),

                Select::make('source')
                    ->label('Show')
                    ->options(LatePaymentsReportBuilder::sourceOptions())
                    ->default(LatePaymentsReportBuilder::SOURCE_ALL)
                    ->native(false)
                    ->live(),

                Select::make('status')
                    ->label('Status')
                    ->options(LatePaymentsReportBuilder::statusOptions())
                    ->default(LatePaymentsReportBuilder::STATUS_OUTSTANDING)
                    ->native(false)
                    ->live(),
            ])
            ->columns(5);
    }

    /**
     * @return array{
     *     title: string,
     *     period_label: string,
     *     source: string,
     *     source_label: string,
     *     status: string,
     *     status_label: string,
     *     from: ?string,
     *     until: ?string,
     *     as_of: string,
     *     rows: list<array{
     *         key: string,
     *         source: string,
     *         source_label: string,
     *         record_id: int,
     *         number: string,
     *         date: ?string,
     *         company: string,
     *         due_date: ?string,
     *         amount: float,
     *         late: bool
     *     }>,
     *     grand_total: float,
     *     late_total: float,
     *     count: int,
     *     late_count: int,
     *     invoice_count: int,
     *     contract_count: int
     * }
     */
    public function report(): array
    {
        return LatePaymentsReportBuilder::build(
            $this->data['from'] ?? null,
            $this->data['until'] ?? null,
            $this->data['source'] ?? LatePaymentsReportBuilder::SOURCE_ALL,
            $this->data['status'] ?? LatePaymentsReportBuilder::STATUS_OUTSTANDING,
        );
    }

    /**
     * @param  array{source: string, record_id: int}  $row
     */
    public function rowUrl(array $row): ?string
    {
        if ($row['source'] === LatePaymentsReportBuilder::SOURCE_CONTRACT) {
            return PaymentResource::getUrl('edit', ['record' => $row['record_id']]);
        }

        return ReportListLinks::invoiceUrl((int) $row['record_id']);
    }

    /**
     * @param  array{contact_id?: int|null}  $row
     */
    public function companyUrl(array $row): ?string
    {
        return ReportListLinks::contactUrl(
            filled($row['contact_id'] ?? null) ? (int) $row['contact_id'] : null
        );
    }

    /**
     * @return array{company: string}|false
     */
    #[Renderless]
    public function updateLatePaymentCompany(string $source, int $recordId, ?string $value): array|false
    {
        $name = filled($value) ? trim((string) $value) : '';
        if ($name === '') {
            Notification::make()
                ->title('Company name is required')
                ->warning()
                ->send();

            return false;
        }

        $contact = match ($source) {
            LatePaymentsReportBuilder::SOURCE_INVOICE => Invoice::query()->with('contact')->find($recordId)?->contact,
            LatePaymentsReportBuilder::SOURCE_CONTRACT => Payment::query()->with('contact')->find($recordId)?->contact,
            default => null,
        };

        if ($contact === null) {
            Notification::make()
                ->title('No company linked to this row')
                ->warning()
                ->send();

            return false;
        }

        $contact->forceFill([
            'company_name' => $name,
        ])->save();

        return ['company' => $name];
    }

    /**
     * Updates invoice payment term (from invoice date → due) or one-time contract due date.
     */
    public function updateLatePaymentDueDate(string $source, int $recordId, ?string $value): bool
    {
        if (! filled($value)) {
            Notification::make()
                ->title('Due date is required')
                ->warning()
                ->send();

            return false;
        }

        try {
            $due = Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            Notification::make()
                ->title('Invalid due date')
                ->warning()
                ->send();

            return false;
        }

        if ($source === LatePaymentsReportBuilder::SOURCE_INVOICE) {
            $invoice = Invoice::query()->with('contact')->find($recordId);
            if ($invoice === null) {
                Notification::make()
                    ->title('Invoice not found')
                    ->danger()
                    ->send();

                return false;
            }

            if ($invoice->invoice_date === null) {
                Notification::make()
                    ->title('Invoice date is missing')
                    ->body('Set the invoice date before editing the due date.')
                    ->warning()
                    ->send();

                return false;
            }

            $term = (int) Carbon::parse($invoice->invoice_date)->startOfDay()->diffInDays($due, false);
            if ($term < 0) {
                Notification::make()
                    ->title('Due date cannot be before invoice date')
                    ->warning()
                    ->send();

                return false;
            }

            $invoice->forceFill([
                'payment_term' => $term,
            ])->save();

            $contact = $invoice->contact;
            if ($contact !== null && (int) ($contact->payment_term ?? -1) !== $term) {
                $contact->forceFill([
                    'payment_term' => $term,
                ])->save();
            }

            return true;
        }

        if ($source === LatePaymentsReportBuilder::SOURCE_CONTRACT) {
            $payment = Payment::query()->find($recordId);
            if ($payment === null) {
                Notification::make()
                    ->title('Contract payment not found')
                    ->danger()
                    ->send();

                return false;
            }

            if (! $payment->isOneTime()) {
                Notification::make()
                    ->title('Recurring contract due dates are calculated')
                    ->body('Edit the contract schedule on the payment page instead.')
                    ->warning()
                    ->send();

                return false;
            }

            $payment->forceFill([
                'due_date' => $due->toDateString(),
            ])->save();

            return true;
        }

        Notification::make()
            ->title('Unknown payment source')
            ->warning()
            ->send();

        return false;
    }

    public function exportCsvAction(): Action
    {
        return Action::make('exportCsv')
            ->label('Export CSV')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->action(fn (): StreamedResponse => $this->exportCsv());
    }

    public function exportExcelAction(): Action
    {
        return Action::make('exportExcel')
            ->label('Export Excel')
            ->icon('heroicon-o-document-arrow-down')
            ->color('gray')
            ->action(fn (): StreamedResponse => $this->exportExcel());
    }

    private function exportCsv(): StreamedResponse
    {
        $report = $this->report();
        $fileName = 'late-payments-'.now()->format('Ymd-His').'.csv';

        ActivityLogger::logReportDownloaded('Late payments CSV', 'csv', properties: [
            'file_name' => $fileName,
            'count' => $report['count'],
            'late_count' => $report['late_count'],
        ]);

        return response()->streamDownload(function () use ($report): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Number', 'Date', 'Company', 'Due date', 'Type', 'Sum', 'Status']);

            foreach ($report['rows'] as $row) {
                fputcsv($out, [
                    $row['number'],
                    $row['date'] ?? '',
                    $row['company'],
                    $row['due_date'] ?? '',
                    $row['source_label'],
                    $this->exportNumber($row['amount']),
                    $row['late'] ? 'Late' : '',
                ]);
            }

            fputcsv($out, [
                'Total',
                '',
                '',
                '',
                '',
                $this->exportNumber($report['grand_total']),
                '',
            ]);

            fclose($out);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function exportExcel(): StreamedResponse
    {
        $report = $this->report();
        $fileName = 'late-payments-'.now()->format('Ymd-His').'.xls';

        ActivityLogger::logReportDownloaded('Late payments XLS', 'xls', properties: [
            'file_name' => $fileName,
            'count' => $report['count'],
            'late_count' => $report['late_count'],
        ]);

        return response()->streamDownload(function () use ($report): void {
            echo '<table border="1"><tr>';
            foreach (['Number', 'Date', 'Company', 'Due date', 'Type', 'Sum', 'Status'] as $header) {
                echo '<th>'.e($header).'</th>';
            }
            echo '</tr>';

            foreach ($report['rows'] as $row) {
                echo '<tr>';
                echo '<td>'.e($row['number']).'</td>';
                echo '<td>'.e($row['date'] ?? '').'</td>';
                echo '<td>'.e($row['company']).'</td>';
                echo '<td>'.e($row['due_date'] ?? '').'</td>';
                echo '<td>'.e($row['source_label']).'</td>';
                echo '<td>'.e($this->exportNumber($row['amount'])).'</td>';
                echo '<td>'.e($row['late'] ? 'Late' : '').'</td>';
                echo '</tr>';
            }

            echo '<tr>';
            echo '<th>Total</th><th></th><th></th><th></th><th></th>';
            echo '<th>'.e($this->exportNumber($report['grand_total'])).'</th>';
            echo '<th></th>';
            echo '</tr></table>';
        }, $fileName, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
        ]);
    }

    private function exportNumber(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }
}
