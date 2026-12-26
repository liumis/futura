<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Concerns\HasReportMonthQuickFilter;
use App\Filament\Admin\Resources\Payments\PaymentResource;
use App\Filament\Admin\Support\ReportListLinks;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\OriginCountry;
use App\Models\Payment;
use App\Services\ActivityLogger;
use App\Services\InvoiceSepaExporter;
use App\Services\InvoicesChartReportBuilder;
use App\Services\OpenInvoicesReportBuilder;
use App\Services\SepaPain001Exporter;
use App\Support\ReportDateRange;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Livewire\Attributes\Url;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use UnitEnum;

class OpenInvoices extends Page implements HasActions, HasForms
{
    use HasReportMonthQuickFilter;
    use InteractsWithActions;
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationLabel = 'Open invoices';

    protected static ?string $title = 'Open invoices';

    protected static string|UnitEnum|null $navigationGroup = 'Finances';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.admin.pages.open-invoices';

    #[Url]
    public string $side = OpenInvoicesReportBuilder::SIDE_RECEIVABLE;

    #[Url]
    public string $bucket = OpenInvoicesReportBuilder::BUCKET_ALL;

    #[Url(as: 'chart_sort')]
    public string $chartSort = '';

    #[Url(as: 'chart_dir')]
    public string $chartSortDirection = 'asc';

    #[Url(as: 'sort')]
    public string $listSort = '';

    #[Url(as: 'dir')]
    public string $listSortDirection = 'asc';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * @var list<string>
     */
    public array $selectedRowKeys = [];

    /**
     * @var array<string, float|string|null>
     */
    public array $paymentAmounts = [];

    public bool $selectAllPayable = false;

    public function mount(): void
    {
        $this->side = OpenInvoicesReportBuilder::normalizeSide($this->side);
        $this->bucket = OpenInvoicesReportBuilder::normalizeBucket($this->bucket);
        $this->data = $this->chartFilterDefaults();
    }

    public function setSide(string $side): void
    {
        $this->side = OpenInvoicesReportBuilder::normalizeSide($side);
        $this->bucket = OpenInvoicesReportBuilder::BUCKET_ALL;
        $this->clearSelection();
    }

    public function setBucket(string $bucket): void
    {
        $this->bucket = OpenInvoicesReportBuilder::normalizeBucket($bucket);
        $this->pruneSelectionToReport();
    }

    public function setChartStatus(string $status): void
    {
        $this->data['status'] = InvoicesChartReportBuilder::normalizeStatus($status);
    }

    public function sortChartBy(string $column): void
    {
        if (! in_array($column, $this->sortableChartColumns(), true)) {
            return;
        }

        if ($this->chartSort === $column) {
            $this->chartSortDirection = $this->chartSortDirection === 'asc' ? 'desc' : 'asc';

            return;
        }

        $this->chartSort = $column;
        $this->chartSortDirection = in_array($column, ['invoice_date', 'due_date', 'amount', 'outstanding', 'late'], true)
            ? 'desc'
            : 'asc';
    }

    public function isChartSortedBy(string $column): bool
    {
        return $this->chartSort === $column;
    }

    public function chartSortDirectionFor(string $column): ?string
    {
        return $this->isChartSortedBy($column) ? $this->chartSortDirection : null;
    }

    public function sortListBy(string $column): void
    {
        if (! in_array($column, $this->sortableListColumns(), true)) {
            return;
        }

        if ($this->listSort === $column) {
            $this->listSortDirection = $this->listSortDirection === 'asc' ? 'desc' : 'asc';

            return;
        }

        $this->listSort = $column;
        $this->listSortDirection = in_array($column, ['term_days', 'total', 'paid', 'outstanding'], true)
            ? 'desc'
            : 'asc';
    }

    public function isListSortedBy(string $column): bool
    {
        return $this->listSort === $column;
    }

    public function listSortDirectionFor(string $column): ?string
    {
        return $this->isListSortedBy($column) ? $this->listSortDirection : null;
    }

    public function updatedData(): void
    {
        $this->pruneSelectionToReport();
    }

    public function updatedSelectedRowKeys(): void
    {
        $this->syncPaymentAmountsForSelection();
        $this->syncSelectAllPayableState();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                ...$this->reportMonthRangeFilters(),

                Select::make('date_basis')
                    ->label('Group by')
                    ->options(InvoicesChartReportBuilder::dateBasisOptions())
                    ->default(InvoicesChartReportBuilder::DATE_BASIS_DUE)
                    ->helperText('Payment due date = invoice date + payment term (cashflow).')
                    ->native(false)
                    ->live(),

                Select::make('direction')
                    ->label('Direction')
                    ->options(InvoicesChartReportBuilder::directionOptions())
                    ->default(InvoicesChartReportBuilder::DIRECTION_ALL)
                    ->native(false)
                    ->live(),

                Select::make('status')
                    ->label('Payment')
                    ->options(InvoicesChartReportBuilder::statusOptions())
                    ->default(InvoicesChartReportBuilder::STATUS_ALL)
                    ->native(false)
                    ->live(),

                Select::make('late_days')
                    ->label('Late days')
                    ->options(InvoicesChartReportBuilder::lateDaysOptions())
                    ->default(InvoicesChartReportBuilder::LATE_ANY)
                    ->native(false)
                    ->live(),

                Select::make('contact_id')
                    ->label('Counterpart')
                    ->options(fn (): array => Contact::query()
                        ->orderBy('company_name')
                        ->pluck('company_name', 'id')
                        ->all())
                    ->searchable()
                    ->preload()
                    ->placeholder('All')
                    ->native(false)
                    ->live(),

                Select::make('country')
                    ->label('Country')
                    ->options(fn (): array => OriginCountry::options())
                    ->searchable()
                    ->preload()
                    ->placeholder('All')
                    ->native(false)
                    ->live(),
            ])
            ->columns(4);
    }

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        if (OpenInvoicesReportBuilder::isChartSide($this->side)) {
            return $this->chartReport();
        }

        $report = OpenInvoicesReportBuilder::build($this->side, $this->bucket);
        $report['rows'] = $this->sortListRows($report['rows'] ?? []);

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    public function chartReport(): array
    {
        $report = InvoicesChartReportBuilder::build(
            $this->data['from'] ?? null,
            $this->data['until'] ?? null,
            $this->data['status'] ?? InvoicesChartReportBuilder::STATUS_ALL,
            $this->data['late_days'] ?? InvoicesChartReportBuilder::LATE_ANY,
            $this->data['contact_id'] ?? null,
            $this->data['country'] ?? null,
            null,
            $this->data['date_basis'] ?? InvoicesChartReportBuilder::DATE_BASIS_DUE,
            $this->data['direction'] ?? InvoicesChartReportBuilder::DIRECTION_ALL,
        );

        $report['rows'] = $this->sortChartRows($report['rows'] ?? []);

        return $report;
    }

    public function invoiceUrl(int $invoiceId): string
    {
        return ReportListLinks::invoiceUrl($invoiceId);
    }

    public function companyUrl(?int $contactId): ?string
    {
        return ReportListLinks::contactUrl($contactId);
    }

    /**
     * @param  array{source?: string, id: int}  $row
     */
    public function rowUrl(array $row): string
    {
        if (($row['source'] ?? 'invoice') === 'contract') {
            return PaymentResource::getUrl('edit', ['record' => $row['id']]);
        }

        return $this->invoiceUrl((int) $row['id']);
    }

    /**
     * @param  array{id?: int, number?: string}  $row
     */
    public function chartRowUrl(array $row): ?string
    {
        $id = (int) ($row['id'] ?? 0);
        if ($id > 0) {
            return ReportListLinks::invoiceUrl($id);
        }

        $number = trim((string) ($row['number'] ?? ''));
        if ($number === '') {
            return Invoices::getUrl();
        }

        return Invoices::getUrl([
            'filters' => [
                'month' => 'any',
                'invoice_number' => $number,
            ],
        ]);
    }

    /**
     * @return list<array{
     *     selection_key: string,
     *     source: string,
     *     record_id: int,
     *     number: string,
     *     company: string,
     *     due_date: ?string,
     *     outstanding: float
     * }>
     */
    public function payableRows(): array
    {
        if (! OpenInvoicesReportBuilder::isPayableSide($this->side)) {
            return [];
        }

        return collect($this->report()['rows'] ?? [])
            ->filter(fn (array $row): bool => (bool) ($row['payable'] ?? false) && (float) ($row['pay_amount'] ?? 0) > 0.004)
            ->map(fn (array $row): array => [
                'selection_key' => (string) $row['selection_key'],
                'source' => (string) $row['source'],
                'record_id' => (int) $row['id'],
                'number' => (string) $row['number'],
                'company' => (string) $row['company'],
                'due_date' => $row['due_date'] ?? null,
                'outstanding' => round((float) $row['pay_amount'], 2),
            ])
            ->values()
            ->all();
    }

    public function selectedPayableCount(): int
    {
        $payableKeys = collect($this->payableRows())->pluck('selection_key')->all();

        return collect($this->selectedRowKeys)
            ->map(fn ($key): string => (string) $key)
            ->filter(fn (string $key): bool => $key !== '' && in_array($key, $payableKeys, true))
            ->unique()
            ->count();
    }

    public function toggleSelectAllPayable(): void
    {
        $payableKeys = collect($this->payableRows())
            ->pluck('selection_key')
            ->map(fn ($key): string => (string) $key)
            ->values()
            ->all();

        if ($this->selectAllPayable || count($this->selectedRowKeys) === count($payableKeys)) {
            $this->clearSelection();

            return;
        }

        $this->selectedRowKeys = $payableKeys;
        $this->selectAllPayable = true;
        $this->syncPaymentAmountsForSelection();
    }

    public function makeBankPaymentAction(): Action
    {
        return Action::make('makeBankPayment')
            ->label(fn (): string => $this->selectedPayableCount() > 0
                ? 'Generate SEPA ('.$this->selectedPayableCount().')'
                : 'Generate SEPA')
            ->icon('heroicon-o-banknotes')
            ->color('primary')
            ->disabled(fn (): bool => $this->selectedPayableCount() < 1)
            ->modalHeading('Generate SEPA payment')
            ->modalDescription('Amounts default to the remaining balance. Change an amount for a partial payment, then download the bank file.')
            ->modalSubmitActionLabel('Download SEPA XML')
            ->modalWidth('4xl')
            ->fillForm(fn (): array => [
                'payments' => $this->sepaPaymentFormRows(),
            ])
            ->schema([
                Repeater::make('payments')
                    ->label('Payments to send')
                    ->helperText('Remove a row to skip it. Amount cannot exceed the remaining balance.')
                    ->table([
                        TableColumn::make('Number'),
                        TableColumn::make('Company'),
                        TableColumn::make('Remaining')
                            ->alignment(Alignment::End)
                            ->width('8rem'),
                        TableColumn::make('Pay now')
                            ->alignment(Alignment::End)
                            ->width('9rem'),
                    ])
                    ->schema([
                        Hidden::make('selection_key'),

                        TextInput::make('number')
                            ->label('Number')
                            ->disabled()
                            ->dehydrated(false),

                        TextInput::make('company')
                            ->label('Company')
                            ->disabled()
                            ->dehydrated(false),

                        TextInput::make('outstanding')
                            ->label('Remaining')
                            ->disabled()
                            ->dehydrated(false)
                            ->prefix('€'),

                        TextInput::make('amount')
                            ->label('Pay now')
                            ->numeric()
                            ->minValue(0.01)
                            ->step(0.01)
                            ->required()
                            ->prefix('€')
                            ->extraInputAttributes(['class' => 'text-right']),
                    ])
                    ->defaultItems(0)
                    ->addable(false)
                    ->deletable()
                    ->reorderable(false)
                    ->columnSpanFull(),
            ])
            ->action(fn (array $data): mixed => $this->makeBankPayment(
                is_array($data['payments'] ?? null) ? $data['payments'] : [],
            ));
    }

    /**
     * @return list<array{selection_key: string, number: string, company: string, outstanding: float, amount: float}>
     */
    public function sepaPaymentFormRows(): array
    {
        $selected = collect($this->selectedRowKeys)
            ->map(fn ($key): string => (string) $key)
            ->filter(fn (string $key): bool => $key !== '')
            ->unique()
            ->values()
            ->all();

        return collect($this->payableRows())
            ->filter(fn (array $row): bool => in_array((string) $row['selection_key'], $selected, true))
            ->map(function (array $row): array {
                $key = (string) $row['selection_key'];
                $outstanding = (float) $row['outstanding'];
                $amount = round((float) ($this->paymentAmounts[$key] ?? $outstanding), 2);
                if ($amount <= 0) {
                    $amount = $outstanding;
                }
                if ($amount > $outstanding) {
                    $amount = $outstanding;
                }

                return [
                    'selection_key' => $key,
                    'number' => (string) $row['number'],
                    'company' => (string) $row['company'],
                    'outstanding' => $outstanding,
                    'amount' => $amount,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  list<array{selection_key?: mixed, amount?: mixed}>  $paymentRows
     */
    public function makeBankPayment(array $paymentRows = []): ?StreamedResponse
    {
        $selectedKeys = collect($this->selectedRowKeys)
            ->map(fn ($key): string => (string) $key)
            ->filter(fn (string $key): bool => $key !== '')
            ->values();

        $rows = collect($paymentRows)
            ->values()
            ->map(function (array $row, int $index) use ($selectedKeys): ?array {
                $key = trim((string) ($row['selection_key'] ?? ''));
                if ($key === '') {
                    $key = (string) ($selectedKeys->get($index) ?? '');
                }
                $amount = round((float) ($row['amount'] ?? 0), 2);

                if ($key === '' || $amount <= 0) {
                    return null;
                }

                return [
                    'selection_key' => $key,
                    'amount' => $amount,
                ];
            })
            ->filter()
            ->keyBy('selection_key')
            ->values();

        if ($rows->isEmpty()) {
            $rows = collect($this->sepaPaymentFormRows())
                ->map(fn (array $row): array => [
                    'selection_key' => (string) $row['selection_key'],
                    'amount' => (float) $row['amount'],
                ])
                ->values();
        }

        if ($rows->isEmpty()) {
            Notification::make()
                ->title('Nothing to pay')
                ->body('Select unpaid supplier invoices or contracts and set an amount greater than zero.')
                ->warning()
                ->send();

            return null;
        }

        $payableByKey = collect($this->payableRows())->keyBy('selection_key');
        $transactions = [];
        $loggedRows = [];

        try {
            foreach ($rows as $row) {
                $payable = $payableByKey->get($row['selection_key']);
                if (! is_array($payable)) {
                    throw new RuntimeException('A selected row is no longer available for payment.');
                }

                $amount = (float) $row['amount'];
                $outstanding = (float) $payable['outstanding'];
                if ($amount > $outstanding + 0.001) {
                    throw new RuntimeException(
                        'Amount '.$amount.' exceeds remaining '.$outstanding.' on '.$payable['number'].'.',
                    );
                }

                $transactions[] = $this->sepaTransactionForPayable($payable, $amount);
                $loggedRows[] = [
                    'selection_key' => $payable['selection_key'],
                    'source' => $payable['source'],
                    'record_id' => $payable['record_id'],
                    'number' => $payable['number'],
                    'company' => $payable['company'],
                    'due_date' => $payable['due_date'],
                    'amount' => $amount,
                ];
            }

            $xml = app(SepaPain001Exporter::class)->buildXmlFromTransactions(
                $transactions,
                null,
                null,
                'OI',
            );
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not generate SEPA payment')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        }

        $filename = 'sepa-open-invoices-'.now()->format('Ymd-His').'.xml';

        ActivityLogger::logReportDownloaded('SEPA open invoices', 'xml', properties: [
            'file_name' => $filename,
            'rows' => $loggedRows,
            'count' => count($loggedRows),
            'total' => round(array_sum(array_column($loggedRows, 'amount')), 2),
        ]);

        return response()->streamDownload(function () use ($xml): void {
            echo $xml;
        }, $filename, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    /**
     * @param  array{selection_key: string, source: string, record_id: int, number: string, company: string, due_date: ?string}  $payable
     * @return array{id: int, name: string, iban: string, bic: string, amount: float, remittance: string}
     */
    private function sepaTransactionForPayable(array $payable, float $amount): array
    {
        $sepa = app(SepaPain001Exporter::class);
        $contact = $this->contactForPayable($payable);

        if ($contact === null) {
            throw new RuntimeException($payable['number'].' has no company.');
        }

        $name = trim((string) ($contact->company_name ?? $payable['company']));

        if ($name === '' || $name === '—') {
            throw new RuntimeException('Company name is missing for '.$payable['number'].'.');
        }

        $iban = $sepa->normalizeIban((string) ($contact->bank_account ?? ''));
        if ($iban === '') {
            throw new RuntimeException(
                'Bank account is missing for '.$name.'. Set it under Finances → Contacts.',
            );
        }

        if (! $sepa->isValidIban($iban)) {
            throw new RuntimeException('Bank account is invalid for '.$name.'.');
        }

        $remittance = $payable['number'];
        if ($payable['source'] === 'contract' && filled($payable['due_date'])) {
            $remittance .= ' '.$payable['due_date'];
        } elseif ($payable['source'] === 'invoice') {
            $invoice = Invoice::query()->find($payable['record_id']);
            if ($invoice !== null) {
                $remittance = app(InvoiceSepaExporter::class)->remittance($invoice);
            }
        }

        return [
            'id' => (int) sprintf('%u', crc32($payable['selection_key'])),
            'name' => $name,
            'iban' => $iban,
            'bic' => $sepa->normalizeBic((string) ($contact->bank_bic ?? '')),
            'amount' => $amount,
            'remittance' => $remittance,
        ];
    }

    /**
     * @param  array{source: string, record_id: int}  $payable
     */
    private function contactForPayable(array $payable): ?Contact
    {
        $contact = null;

        if ($payable['source'] === 'invoice') {
            $contact = Invoice::query()->with('contact')->find($payable['record_id'])?->contact;
        } elseif ($payable['source'] === 'contract') {
            $contact = Payment::query()->with('contact')->find($payable['record_id'])?->contact;
        }

        return $contact instanceof Contact ? $contact : null;
    }

    private function pruneSelectionToReport(): void
    {
        $payableKeys = collect($this->payableRows())->pluck('selection_key')->all();

        $this->selectedRowKeys = collect($this->selectedRowKeys)
            ->map(fn ($key): string => (string) $key)
            ->filter(fn (string $key): bool => in_array($key, $payableKeys, true))
            ->unique()
            ->values()
            ->all();

        $this->paymentAmounts = collect($this->paymentAmounts)
            ->filter(fn ($amount, $key): bool => in_array((string) $key, $payableKeys, true))
            ->all();

        $this->syncPaymentAmountsForSelection();
        $this->syncSelectAllPayableState();
    }

    private function syncPaymentAmountsForSelection(): void
    {
        $byKey = collect($this->payableRows())->keyBy('selection_key');

        foreach ($this->selectedRowKeys as $rawKey) {
            $key = (string) $rawKey;
            $row = $byKey->get($key);
            if ($row === null) {
                continue;
            }

            if (! array_key_exists($key, $this->paymentAmounts) || $this->paymentAmounts[$key] === null || $this->paymentAmounts[$key] === '') {
                $this->paymentAmounts[$key] = $row['outstanding'];
            }
        }
    }

    private function syncSelectAllPayableState(): void
    {
        $payableCount = count($this->payableRows());
        $this->selectAllPayable = $payableCount > 0
            && $this->selectedPayableCount() === $payableCount;
    }

    private function clearSelection(): void
    {
        $this->selectedRowKeys = [];
        $this->selectAllPayable = false;
        $this->paymentAmounts = [];
    }

    /**
     * @return array<string, mixed>
     */
    private function chartFilterDefaults(): array
    {
        return [
            ...ReportDateRange::lastMonthFill(),
            'date_basis' => InvoicesChartReportBuilder::DATE_BASIS_DUE,
            'direction' => InvoicesChartReportBuilder::DIRECTION_ALL,
            'status' => InvoicesChartReportBuilder::STATUS_ALL,
            'late_days' => InvoicesChartReportBuilder::LATE_ANY,
            'contact_id' => null,
            'country' => null,
        ];
    }

    /**
     * @return list<string>
     */
    private function sortableChartColumns(): array
    {
        return [
            'number',
            'invoice_date',
            'company',
            'due_date',
            'status',
            'amount',
            'outstanding',
            'late',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortChartRows(array $rows): array
    {
        $column = in_array($this->chartSort, $this->sortableChartColumns(), true)
            ? $this->chartSort
            : '';

        if ($column === '') {
            return $rows;
        }

        $direction = $this->chartSortDirection === 'desc' ? 'desc' : 'asc';

        usort($rows, function (array $left, array $right) use ($column, $direction): int {
            $comparison = $this->chartSortValue($left, $column) <=> $this->chartSortValue($right, $column);

            if ($comparison === 0) {
                $comparison = [(string) ($left['company'] ?? ''), (string) ($left['number'] ?? '')]
                    <=> [(string) ($right['company'] ?? ''), (string) ($right['number'] ?? '')];
            }

            return $direction === 'desc' ? -$comparison : $comparison;
        });

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function chartSortValue(array $row, string $column): float|int|string
    {
        return match ($column) {
            'amount', 'outstanding' => round((float) ($row[$column] ?? 0), 2),
            'late' => (int) ($row['days_until_due'] ?? 9999),
            'status' => mb_strtolower(trim((string) ($row['status_label'] ?? $row['status'] ?? ''))),
            'invoice_date', 'due_date' => (string) ($row[$column] ?? ''),
            default => mb_strtolower(trim((string) ($row[$column] ?? ''))),
        };
    }

    /**
     * @return list<string>
     */
    private function sortableListColumns(): array
    {
        return [
            'company',
            'number',
            'due_date',
            'term_days',
            'days',
            'total',
            'paid',
            'outstanding',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortListRows(array $rows): array
    {
        $column = in_array($this->listSort, $this->sortableListColumns(), true)
            ? $this->listSort
            : '';

        if ($column === '') {
            return $rows;
        }

        $direction = $this->listSortDirection === 'desc' ? 'desc' : 'asc';

        usort($rows, function (array $left, array $right) use ($column, $direction): int {
            $comparison = $this->listSortValue($left, $column) <=> $this->listSortValue($right, $column);

            if ($comparison === 0) {
                $comparison = [(string) ($left['company'] ?? ''), (string) ($left['number'] ?? '')]
                    <=> [(string) ($right['company'] ?? ''), (string) ($right['number'] ?? '')];
            }

            return $direction === 'desc' ? -$comparison : $comparison;
        });

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function listSortValue(array $row, string $column): float|int|string
    {
        return match ($column) {
            'total', 'paid', 'outstanding' => round((float) ($row[$column] ?? 0), 2),
            'term_days' => (int) ($row['term_days'] ?? 0),
            'days' => $row['days'] === null ? 9999 : (int) $row['days'],
            'due_date' => (string) ($row['due_date'] ?? ''),
            default => mb_strtolower(trim((string) ($row[$column] ?? ''))),
        };
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }
}
