<?php

namespace App\Filament\Admin\Pages;

use App\Enums\BankStatementDirection;
use App\Exceptions\BankStatementDuplicateException;
use App\Exceptions\BankStatementForeignAccountException;
use App\Exceptions\BankStatementXmlException;
use App\Filament\Admin\Concerns\PrefillsInvoiceFromOcr;
use App\Filament\Admin\Resources\BusinessTripRequests\BusinessTripRequestResource;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Resources\Payments\PaymentResource;
use App\Jobs\ImportBankStatementJob;
use App\Models\BankStatementImport;
use App\Models\BankStatementTransaction;
use App\Models\BusinessTripRequest;
use App\Models\CompanyBankAccount;
use App\Models\Contact;
use App\Models\Currency;
use App\Models\Document;
use App\Models\EmployeeMonthlyPayment;
use App\Models\EmployeePaymentReport;
use App\Models\ExpenseType;
use App\Models\IncomeType;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\BankStatementDocumentGenerator;
use App\Services\BankStatements\BankStatementBalanceCheck;
use App\Services\BankStatements\BankStatementBusinessTripMatcher;
use App\Services\BankStatements\BankStatementDirectionResolver;
use App\Services\BankStatements\BankStatementDocumentMatcher;
use App\Services\BankStatements\BankStatementForeignImportCleaner;
use App\Services\BankStatements\BankStatementImporter;
use App\Services\BankStatements\BankStatementInvoiceCreator;
use App\Services\BankStatements\BankStatementInvoiceMatcher;
use App\Services\BankStatements\BankStatementMissingDocumentsPdfGenerator;
use App\Services\BankStatements\BankStatementPaymentMatcher;
use App\Services\BankStatements\BankStatementSalaryMatcher;
use App\Services\BankStatements\PendingBankStatementImports;
use App\Services\SharepointBankStatementUploader;
use App\Support\Money;
use App\Support\UploadLimits;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class BankStatements extends Page implements HasForms
{
    use InteractsWithForms;
    use PrefillsInvoiceFromOcr;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static ?string $navigationLabel = 'Bank statements';

    protected static ?string $title = 'Bank statements';

    protected static string|UnitEnum|null $navigationGroup = 'Finances';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'bank-statements';

    protected string $view = 'filament.admin.pages.bank-statements';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * @var array<string, mixed>|null
     */
    #[Url(as: 'filters', history: true)]
    public ?array $filters = [];

    /**
     * Cap hydrated/rendered rows so Cloudflare cannot 504 on large months.
     */
    public int $rowLimit = 100;

    public int $filteredRowCount = 0;

    /** Tracks whether a PDF background import was in progress (for finish toast). */
    public bool $watchingPendingPdfImports = false;

    /** Prevents re-entrant auto-import while import() clears the upload field. */
    public bool $bankStatementImportBusy = false;

    /**
     * Selected bank-statement line IDs for bulk delete.
     *
     * @var list<string>
     */
    public array $selectedTransactionIds = [];

    /**
     * Full-filter month totals (not limited to the visible page of rows).
     *
     * @var array<string, array{income: float, outcome: float, net: float, count: int, banks: string}>
     */
    private array $monthSummariesByKey = [];

    /**
     * Request-local cache so Scan for links + the blade render do not run matching twice.
     */
    private ?Collection $monthGroupsCache = null;

    private ?string $monthGroupsCacheKey = null;

    /**
     * @return array<int, string>
     */
    protected function getForms(): array
    {
        return [
            'form',
            'filtersForm',
        ];
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    /**
     * True while files sit in the upload field before auto-import finishes clearing them.
     */
    public function hasStagedUploadFiles(): bool
    {
        if ($this->bankStatementImportBusy) {
            return false;
        }

        $paths = $this->data['file_paths'] ?? $this->data['xml_paths'] ?? [];

        if (is_string($paths)) {
            return trim($paths) !== '';
        }

        if (! is_array($paths)) {
            return false;
        }

        foreach ($paths as $path) {
            if (is_string($path) && trim($path) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Import as soon as FilePond finishes staging every selected file on disk.
     */
    public function importWhenUploadReady(mixed $state = null): void
    {
        if ($this->bankStatementImportBusy) {
            return;
        }

        $paths = $state ?? ($this->data['file_paths'] ?? $this->data['xml_paths'] ?? []);

        if (is_string($paths)) {
            $paths = $paths !== '' ? [$paths] : [];
        }

        if (! is_array($paths) || $paths === []) {
            return;
        }

        $ready = [];

        foreach ($paths as $path) {
            if ($path instanceof TemporaryUploadedFile) {
                // Still uploading — wait for the next state update.
                return;
            }

            if (! is_string($path) || trim($path) === '') {
                continue;
            }

            if (! Storage::disk('local')->exists($path)) {
                return;
            }

            $ready[] = $path;
        }

        if ($ready === []) {
            return;
        }

        $this->bankStatementImportBusy = true;

        try {
            $this->import();
        } finally {
            $this->bankStatementImportBusy = false;
        }
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        $staging = fn (): bool => $this->hasStagedUploadFiles();

        return [
            Action::make('scanSuggestedLinks')
                ->label('Scan for links')
                ->icon('heroicon-o-magnifying-glass-circle')
                ->color('primary')
                ->tooltip('Find invoice, contract, and salary (DU) matches for unlinked bank payments')
                ->disabled($staging)
                ->action(fn () => $this->scanSuggestedLinks()),

            Action::make('confirmAllSuggestedLinks')
                ->label('Confirm all suggested')
                ->icon('heroicon-o-link')
                ->color('gray')
                ->tooltip('Link every currently suggested invoice, contract, or salary payment')
                ->disabled($staging)
                ->requiresConfirmation()
                ->modalHeading('Confirm all suggested links')
                ->modalDescription('This will link every bank payment that currently has a suggested invoice, contract, or salary payslip (respecting active filters).')
                ->modalSubmitActionLabel('Confirm all')
                ->action(fn () => $this->confirmAllSuggestedLinks()),

            Action::make('exportMissingExcel')
                ->label('Export missing (Excel)')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->disabled($staging)
                ->action(fn (): StreamedResponse => $this->exportMissingDocumentsExcel()),

            Action::make('exportMissingPdf')
                ->label('Export missing (PDF)')
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->disabled($staging)
                ->action(function () {
                    $transactions = $this->missingDocumentTransactions();
                    $fileName = 'bank-statements-missing-'.now()->format('Ymd-His').'.pdf';

                    ActivityLogger::logReportDownloaded('Bank statements missing documents PDF', 'pdf', properties: [
                        'file_name' => $fileName,
                        'count' => $transactions->count(),
                    ]);

                    return response()->streamDownload(
                        function () use ($transactions): void {
                            echo BankStatementMissingDocumentsPdfGenerator::generate($transactions);
                        },
                        $fileName,
                        ['Content-Type' => 'application/pdf'],
                    );
                }),

            Action::make('deleteForeignImports')
                ->label('Delete Not My Company')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->tooltip('Remove imports whose statement IBAN is not a My Company account (including SharePoint files)')
                ->visible(fn (): bool => BankStatementForeignImportCleaner::count() > 0)
                ->disabled($staging)
                ->requiresConfirmation()
                ->modalHeading('Delete Not My Company imports?')
                ->modalDescription(function (): string {
                    $imports = BankStatementForeignImportCleaner::foreignImports();
                    $lines = $imports->sum(fn (BankStatementImport $import): int => $import->transactions->count());
                    $withSharepoint = $imports->filter(fn (BankStatementImport $import): bool => $import->hasSharepointLink() || $import->document_id !== null)->count();

                    return 'This will permanently delete '.$imports->count()
                        .' import(s) ('.$lines.' line(s)), including '
                        .$withSharepoint.' SharePoint/document file(s). Linked invoice/payment links on those lines will be removed. This cannot be undone.';
                })
                ->modalSubmitActionLabel('Delete foreign imports')
                ->action(fn () => $this->deleteForeignImports()),
        ];
    }

    public function mount(): void
    {
        $this->form->fill([]);

        $filters = is_array($this->filters) ? $this->filters : [];
        if (blank($filters['month'] ?? null)) {
            $filters['month'] = 'last';
        }
        $this->filters = $filters;
        $this->filtersForm->fill($filters);
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('filters')
            ->components([
                Grid::make(12)
                    ->schema([
                        Select::make('counterpart')
                            ->label('Counterpart')
                            ->options(fn (): array => $this->counterpartOptions())
                            ->getSearchResultsUsing(fn (string $search): array => $this->counterpartOptions($search))
                            ->getOptionLabelUsing(fn ($value): ?string => filled($value) ? (string) $value : null)
                            ->searchable()
                            ->placeholder('All counterparts')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 12, 'md' => 4]),

                        TextInput::make('description')
                            ->label('Search')
                            ->placeholder('Payment details, invoice no…')
                            ->live(debounce: 400)
                            ->columnSpan(['default' => 12, 'md' => 5]),

                        Select::make('month')
                            ->label('Month')
                            ->options(fn (): array => $this->monthFilterOptions())
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 12, 'md' => 3]),
                    ]),

                Grid::make(12)
                    ->schema([
                        Select::make('bank_account')
                            ->label('Bank account')
                            ->options(fn (): array => $this->bankAccountOptions())
                            ->getSearchResultsUsing(fn (string $search): array => $this->bankAccountOptions($search))
                            ->getOptionLabelUsing(function ($value): ?string {
                                if (! filled($value)) {
                                    return null;
                                }

                                return $this->bankAccountOptions()[(string) $value] ?? (string) $value;
                            })
                            ->searchable()
                            ->placeholder('All accounts')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 12, 'md' => 4]),

                        Select::make('direction')
                            ->label('Direction')
                            ->options([
                                BankStatementDirection::Credit->value => BankStatementDirection::Credit->label(),
                                BankStatementDirection::Debit->value => BankStatementDirection::Debit->label(),
                                'own' => 'Between own accounts',
                                'foreign' => 'Not My Company account',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 4]),

                        Select::make('link_status')
                            ->label('Document')
                            ->options([
                                'suggested' => 'Suggested matches',
                                'linked' => 'Linked to document',
                                'no_document' => 'Own accounts / bank fee / no document / historical',
                                'historical' => 'Historical data',
                                'missing' => 'Needs document',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 4]),
                    ]),

                Grid::make(12)
                    ->schema([
                        Select::make('payment_status')
                            ->label('Payment')
                            ->options([
                                'paid' => 'Paid',
                                'partly_paid' => 'Partly paid',
                                'overpaid' => 'Overpayment',
                                'settled' => 'Settled',
                                'underpaid' => 'Sum mismatch',
                                'unpaid' => 'Not paid',
                                'refund' => 'Refund',
                                'refunded' => 'Refunded',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 4]),

                        Select::make('comment')
                            ->label('Comment')
                            ->options([
                                'with' => 'With comment',
                                'without' => 'No comment',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 4]),
                    ]),
            ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Textarea::make('comment')
                    ->label('Comment (optional)')
                    ->helperText('Fill this before dropping files if you want it on the import.')
                    ->rows(2)
                    ->maxLength(1000)
                    ->nullable()
                    ->columnSpanFull(),

                FileUpload::make('file_paths')
                    ->label('Upload bank statements')
                    ->helperText(UploadLimits::withExistingNote('Import starts automatically when the upload finishes — no Upload click needed. XML / Excel import immediately. PDF import runs in the background (OCR ~1–2 min) — a yellow banner stays on this page until it finishes, and the bell gets a notification. Multi-account PDFs are split by account; long scans may hit OCR page limits. Duplicates are skipped. Files go to SharePoint as Documents (Banko išrašas).'))
                    ->acceptedFileTypes([
                        'application/xml',
                        'text/xml',
                        'text/plain',
                        'application/octet-stream',
                        'application/pdf',
                        'application/vnd.ms-excel',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        '.xml',
                        '.xls',
                        '.xlsx',
                        '.pdf',
                    ])
                    ->maxSize(UploadLimits::MAX_KILOBYTES)
                    ->multiple()
                    ->disk('local')
                    ->directory('bank-statements')
                    ->visibility('private')
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (mixed $state, mixed $livewire): void {
                        if ($livewire instanceof self) {
                            $livewire->importWhenUploadReady($state);
                        }
                    })
                    ->columnSpanFull(),
            ]);
    }

    public function import(): void
    {
        $state = $this->form->getState();
        $paths = $state['file_paths'] ?? $state['xml_paths'] ?? [];

        if (is_string($paths)) {
            $paths = [$paths];
        }

        if (! is_array($paths) || $paths === []) {
            Notification::make()
                ->title('No file selected')
                ->warning()
                ->send();

            return;
        }

        if (! SharepointSetting::instance()->isReady()) {
            Notification::make()
                ->title('SharePoint is not configured')
                ->body('Enable SharePoint under System → Integrations → SharePoint. Bank statements are stored only in the bank-statements folder there.')
                ->danger()
                ->send();

            return;
        }

        $importer = app(BankStatementImporter::class);
        $imported = 0;
        $skipped = 0;
        $files = 0;
        $queuedPdfs = 0;
        $errors = [];
        $duplicates = [];
        $foreign = [];
        $importIds = [];
        $comment = isset($state['comment']) ? (string) $state['comment'] : null;
        $userId = auth()->id();

        foreach ($paths as $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }

            if (! Storage::disk('local')->exists($path)) {
                $errors[] = basename($path).': uploaded file not found.';

                continue;
            }

            // PDF OCR often exceeds Cloudflare/proxy limits (~30–60s) — finish the HTTP
            // response first, then import in the same request lifecycle.
            if (str_ends_with(strtolower($path), '.pdf')) {
                $filename = basename($path);
                PendingBankStatementImports::add(
                    $userId !== null ? (int) $userId : null,
                    $filename,
                );
                ImportBankStatementJob::dispatch(
                    $path,
                    $filename,
                    $userId !== null ? (int) $userId : null,
                    $comment,
                )->afterResponse();
                $queuedPdfs++;

                continue;
            }

            $absolutePath = Storage::disk('local')->path($path);
            $binary = (string) Storage::disk('local')->get($path);

            try {
                $result = $importer->importFile(
                    $absolutePath,
                    basename($path),
                    $path,
                    $userId,
                    $comment,
                );
            } catch (BankStatementForeignAccountException $exception) {
                $foreign[] = basename($path).': '.$exception->getMessage();

                continue;
            } catch (BankStatementDuplicateException $exception) {
                $duplicates[] = basename($path).': '.$exception->getMessage();

                continue;
            } catch (BankStatementXmlException $exception) {
                $errors[] = basename($path).': '.$exception->getMessage();

                continue;
            }

            try {
                SharepointBankStatementUploader::ingestLocalFile($result['import'], $binary, $path);
            } catch (\Throwable $exception) {
                $errors[] = basename($path).': lines were saved, but SharePoint upload failed: '.$exception->getMessage();
                $files++;
                $imported += $result['imported'];
                $skipped += $result['skipped'];
                $importIds[] = (int) $result['import']->getKey();

                continue;
            }

            try {
                BankStatementDocumentGenerator::syncForImport(
                    $result['import']->fresh() ?? $result['import'],
                    auth()->user(),
                );
            } catch (\Throwable $exception) {
                $errors[] = basename($path).': stored on SharePoint, but Documents entry failed: '.$exception->getMessage();
            }

            $files++;
            $imported += $result['imported'];
            $skipped += $result['skipped'];
            $importIds[] = (int) $result['import']->getKey();
        }

        $authorityLinked = 0;
        if ($importIds !== []) {
            $newIds = BankStatementTransaction::query()
                ->whereIn('bank_statement_import_id', $importIds)
                ->pluck('id');
            BankStatementInvoiceMatcher::autoLinkUnlinked($newIds);
            $authorityLinked = BankStatementDocumentMatcher::autoLinkUnlinkedAuthorityDeclarations($newIds);
        }

        if ($queuedPdfs > 0) {
            $this->watchingPendingPdfImports = true;
            Notification::make()
                ->title($queuedPdfs === 1 ? 'PDF import started' : $queuedPdfs.' PDF imports started')
                ->body('OCR usually takes 1–2 minutes. Keep this page open — the yellow banner shows progress, and the bell notification appears when it finishes.')
                ->info()
                ->persistent()
                ->send();
        }

        if ($files > 0) {
            $body = $imported.' new line(s) stored';
            if ($skipped > 0) {
                $body .= ', '.$skipped.' already in the system';
            }
            $body .= ' from '.$files.' file(s).';
            $unlinked = BankStatementTransaction::query()
                ->withoutLinkedDocument()
                ->get();
            $suggestedInvoices = BankStatementInvoiceMatcher::suggestFor($unlinked)->count();
            $suggestedPayments = BankStatementPaymentMatcher::suggestFor($unlinked)->count();
            $suggestedSalaries = BankStatementSalaryMatcher::suggestFor($unlinked)->count();
            if ($suggestedInvoices > 0) {
                $body .= ' '.$suggestedInvoices.' existing invoice(s) can be confirmed.';
            }
            if ($suggestedPayments > 0) {
                $body .= ' '.$suggestedPayments.' existing contract(s) can be confirmed.';
            }
            if ($suggestedSalaries > 0) {
                $body .= ' '.$suggestedSalaries.' salary payment(s) can be confirmed.';
            }
            if ($authorityLinked > 0) {
                $body .= ' '.$authorityLinked.' VMI/Sodra line(s) linked to existing declarations.';
            }

            Notification::make()
                ->title('Bank statement imported')
                ->body($body)
                ->success()
                ->send();
        }

        foreach ($duplicates as $duplicate) {
            Notification::make()
                ->title('Already imported')
                ->body($duplicate)
                ->warning()
                ->persistent()
                ->send();
        }

        foreach ($foreign as $message) {
            Notification::make()
                ->title('Not a My Company account')
                ->body($message)
                ->warning()
                ->persistent()
                ->send();
        }

        foreach ($errors as $error) {
            Notification::make()
                ->title('Bank statement could not be imported')
                ->body($error)
                ->danger()
                ->send();
        }

        $this->form->fill([]);
    }

    public function deleteForeignImports(): void
    {
        $count = BankStatementForeignImportCleaner::count();
        if ($count === 0) {
            Notification::make()
                ->title('Nothing to delete')
                ->body('No imports use a statement IBAN outside My Company accounts.')
                ->info()
                ->send();

            return;
        }

        try {
            $stats = BankStatementForeignImportCleaner::deleteAll();
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Could not delete foreign imports')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->selectedTransactionIds = [];
        $this->monthGroupsCache = null;
        $this->monthGroupsCacheKey = null;

        Notification::make()
            ->title('Foreign imports deleted')
            ->body(
                $stats['imports'].' import(s), '.$stats['transactions'].' line(s) removed'
                .($stats['sharepoint'] > 0 ? ', '.$stats['sharepoint'].' SharePoint/document file(s) deleted.' : '.')
            )
            ->success()
            ->send();
    }

    public function clearTransactionSelection(): void
    {
        $this->selectedTransactionIds = [];
    }

    /**
     * @return list<int>
     */
    public function listedTransactionIds(): array
    {
        return $this->getMonthGroups()
            ->flatten(1)
            ->map(fn (BankStatementTransaction $transaction): int => (int) $transaction->getKey())
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Visible lines whose statement/counterpart sides are both outside My Company.
     *
     * @return list<int>
     */
    public function listedForeignTransactionIds(): array
    {
        return $this->getMonthGroups()
            ->flatten(1)
            ->filter(fn (BankStatementTransaction $transaction): bool => $transaction->hasForeignAccountWarning())
            ->map(fn (BankStatementTransaction $transaction): int => (int) $transaction->getKey())
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    public function selectForeignTransactions(): void
    {
        $ids = $this->listedForeignTransactionIds();
        if ($ids === []) {
            Notification::make()
                ->title('No Not My Company lines')
                ->body('Nothing on this page is flagged as outside My Company accounts.')
                ->info()
                ->send();

            return;
        }

        $this->selectedTransactionIds = array_map(
            static fn (int $id): string => (string) $id,
            $ids,
        );
    }

    public function deleteForeignTransactions(): void
    {
        $this->deleteTransactionsByIds($this->listedForeignTransactionIds());
    }

    public function toggleSelectAllTransactions(): void
    {
        $listedIds = $this->listedTransactionIds();
        if ($listedIds === []) {
            $this->selectedTransactionIds = [];

            return;
        }

        $selected = collect($this->selectedTransactionIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($selected === collect($listedIds)->sort()->values()->all()) {
            $this->selectedTransactionIds = [];

            return;
        }

        $this->selectedTransactionIds = array_map(
            static fn (int $id): string => (string) $id,
            $listedIds,
        );
    }

    public function deleteTransaction(int $transactionId): void
    {
        $this->deleteTransactionsByIds([$transactionId]);
    }

    public function deleteSelectedTransactions(): void
    {
        $ids = collect($this->selectedTransactionIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $this->deleteTransactionsByIds($ids);
    }

    /**
     * @param  list<int>  $ids
     */
    private function deleteTransactionsByIds(array $ids): void
    {
        if ($ids === []) {
            Notification::make()
                ->title('Nothing selected')
                ->body('Select one or more bank lines to delete.')
                ->info()
                ->send();

            return;
        }

        $deleted = 0;
        $importsCleaned = 0;

        try {
            DB::transaction(function () use ($ids, &$deleted, &$importsCleaned): void {
                $transactions = BankStatementTransaction::query()
                    ->whereIn('id', $ids)
                    ->get();

                $importIds = $transactions
                    ->pluck('bank_statement_import_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                foreach ($transactions as $transaction) {
                    BankStatementInvoiceMatcher::unlink($transaction);
                    BankStatementPaymentMatcher::unlink($transaction->fresh() ?? $transaction);
                    BankStatementSalaryMatcher::unlink($transaction->fresh() ?? $transaction);
                    BankStatementBusinessTripMatcher::unlink($transaction->fresh() ?? $transaction);
                    BankStatementDocumentMatcher::unlink($transaction->fresh() ?? $transaction);
                    ($transaction->fresh() ?? $transaction)->delete();
                    $deleted++;
                }

                foreach ($importIds as $importId) {
                    $import = BankStatementImport::query()->find($importId);
                    if (! $import instanceof BankStatementImport) {
                        continue;
                    }

                    if ($import->transactions()->exists()) {
                        continue;
                    }

                    BankStatementForeignImportCleaner::deleteImport($import);
                    $importsCleaned++;
                }
            });
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Could not delete bank lines')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->selectedTransactionIds = [];
        $this->monthGroupsCache = null;
        $this->monthGroupsCacheKey = null;

        $body = $deleted.' line(s) deleted.';
        if ($importsCleaned > 0) {
            $body .= ' '.$importsCleaned.' empty import(s) and related SharePoint/document file(s) removed.';
        }

        Notification::make()
            ->title('Bank lines deleted')
            ->body($body)
            ->success()
            ->send();
    }

    #[Renderless]
    public function updateCounterpart(int $transactionId, ?string $value): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $counterpart = filled($value) ? trim($value) : null;

        if ((string) ($transaction->counterpart_name ?? '') === (string) ($counterpart ?? '')) {
            return;
        }

        $fingerprint = $this->fingerprintForCounterpartChange($transaction, $counterpart);

        $transaction->forceFill([
            'counterpart_name' => $counterpart,
            'fingerprint' => $fingerprint,
        ])->save();
    }

    #[Renderless]
    public function updateCounterpartIban(int $transactionId, ?string $value): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $iban = filled($value) ? strtoupper(preg_replace('/\s+/', '', trim((string) $value)) ?? '') : null;
        $iban = $iban === '' ? null : $iban;

        if ((string) ($transaction->counterpart_iban ?? '') === (string) ($iban ?? '')) {
            return;
        }

        $transaction->forceFill([
            'counterpart_iban' => $iban,
        ]);
        $fingerprint = $this->fingerprintForCounterpartChange($transaction, $transaction->counterpart_name);

        $transaction->forceFill([
            'counterpart_iban' => $iban,
            'fingerprint' => $fingerprint,
        ])->save();
    }

    /**
     * Inline booking date edit (re-renders so month filters / stacks stay in sync).
     */
    public function updateBookingDate(int $transactionId, ?string $value): bool
    {
        $transaction = $this->resolveTransaction($transactionId);

        if (! filled($value)) {
            Notification::make()
                ->title('Date is required')
                ->warning()
                ->send();

            return false;
        }

        try {
            $date = Carbon::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            Notification::make()
                ->title('Invalid date')
                ->warning()
                ->send();

            return false;
        }

        if (optional($transaction->booking_date)?->toDateString() === $date) {
            return true;
        }

        $monthKey = Carbon::parse($date)->format('Y-m');

        $transaction->forceFill([
            'booking_date' => $date,
            'month_key' => $monthKey,
        ]);
        $fingerprint = $this->fingerprintForCounterpartChange($transaction, $transaction->counterpart_name);

        $transaction->forceFill([
            'booking_date' => $date,
            'month_key' => $monthKey,
            'fingerprint' => $fingerprint,
        ])->save();

        return true;
    }

    #[Renderless]
    public function updateDescription(int $transactionId, ?string $value): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $description = filled($value) ? trim($value) : null;

        if ((string) ($transaction->description ?? '') === (string) ($description ?? '')) {
            return;
        }

        $transaction->update([
            'description' => $description,
        ]);
    }

    #[Renderless]
    public function updateComment(int $transactionId, ?string $value): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $comment = filled($value) ? trim($value) : null;

        if ((string) ($transaction->comment ?? '') === (string) ($comment ?? '')) {
            return;
        }

        $transaction->update([
            'comment' => $comment,
        ]);
    }

    public function updateDirection(int $transactionId, string $direction): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $next = BankStatementDirection::tryFrom($direction);

        if ($next === null || $transaction->direction === $next) {
            return;
        }

        $fingerprint = $this->fingerprintForCounterpartChange(
            $transaction->forceFill(['direction' => $next]),
            $transaction->counterpart_name,
        );

        // forceFill above mutated in-memory direction for fingerprint; persist both.
        $transaction->forceFill([
            'direction' => $next,
            'fingerprint' => $fingerprint,
        ])->save();
    }

    public function updateFinanceCategory(int $invoiceId, ?string $value): void
    {
        $value = filled($value) ? trim((string) $value) : null;
        Invoice::query()
            ->findOrFail($invoiceId)
            ->applyFinanceCategory($value, propagateToContactSiblings: $value !== null);
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function financeCategorySelectOptions(): array
    {
        return Invoice::financeCategorySelectOptions();
    }

    private function fingerprintForCounterpartChange(BankStatementTransaction $transaction, ?string $counterpart): string
    {
        $payload = [
            'counterpart_name' => $counterpart,
            'direction' => $transaction->direction,
            'amount' => $transaction->amount,
            'currency' => $transaction->currency,
            'account_iban' => $transaction->account_iban,
            'booking_date' => optional($transaction->booking_date)?->toDateString() ?? (string) $transaction->booking_date,
            'account_servicer_ref' => $transaction->account_servicer_ref,
            'end_to_end_id' => $transaction->end_to_end_id,
            'transaction_id' => $transaction->transaction_id,
            'counterpart_iban' => $transaction->counterpart_iban,
        ];

        $newFingerprint = app(BankStatementImporter::class)->fingerprint($payload);

        if ($newFingerprint === $transaction->fingerprint) {
            return $transaction->fingerprint;
        }

        $collision = BankStatementTransaction::query()
            ->where('fingerprint', $newFingerprint)
            ->whereKeyNot($transaction->getKey())
            ->exists();

        return $collision ? $transaction->fingerprint : $newFingerprint;
    }

    public function createInvoiceAction(): Action
    {
        return Action::make('createInvoice')
            ->modalHeading(function (array $arguments): string {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $label = trim(implode(' · ', array_filter([
                    optional($transaction->booking_date)->format('Y-m-d'),
                    $transaction->counterpart_name,
                    Money::format($transaction->amount),
                ])));

                return $label !== '' ? 'Create invoice — '.$label : 'Create invoice';
            })
            ->modalSubmitActionLabel('Create invoice')
            ->modalCancelActionLabel('Cancel')
            ->modalWidth('4xl')
            ->schema([
                Hidden::make('is_income'),
                Hidden::make('is_own_account'),

                FileUpload::make('pdf_path')
                    ->label('Invoice file')
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                    ->maxSize(UploadLimits::MAX_KILOBYTES)
                    ->disk('public')
                    ->directory('invoices')
                    ->required()
                    ->helperText(UploadLimits::withExistingNote('PDF, JPG, or PNG. Readable files are scanned and used to prefill the form. Stored on SharePoint in invoices/{year}/{month}.'))
                    ->columnSpanFull()
                    ->live()
                    ->afterStateUpdated(function (mixed $state, callable $set): void {
                        $this->applyOcrPrefill($state, $set);
                    })
                    ->downloadable()
                    ->openable(),

                Grid::make(2)->schema([
                    Select::make('contact_id')
                        ->label('Company')
                        ->options(fn (): array => Contact::query()->orderBy('company_name')->pluck('company_name', 'id')->all())
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->live()
                        ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                            $contact = Contact::query()->find($state);
                            $parsed = Invoice::parseFinanceTypeFilterValue($contact?->defaultFinanceTypeValue());
                            if (filter_var($get('is_own_account'), FILTER_VALIDATE_BOOLEAN)) {
                                return;
                            }
                            if (filter_var($get('is_income'), FILTER_VALIDATE_BOOLEAN)) {
                                if ($parsed['income_type_id'] !== null) {
                                    $set('income_type_id', $parsed['income_type_id']);
                                }

                                return;
                            }
                            if ($parsed['expense_type_id'] !== null) {
                                $set('expense_type_id', $parsed['expense_type_id']);
                            }
                        }),

                    TextInput::make('provider_company_name')
                        ->label('Provider / company name')
                        ->maxLength(255),

                    Select::make('create_contact_if_missing')
                        ->label('Missing company handling')
                        ->options([
                            1 => 'Create new contact automatically',
                            0 => 'Do not create contact',
                        ])
                        ->native(false)
                        ->dehydrated(),

                    TextInput::make('invoice_number')
                        ->label('Invoice no')
                        ->maxLength(255)
                        ->unique(Invoice::class, 'invoice_number')
                        ->validationMessages([
                            'unique' => 'This invoice number is already in the system.',
                        ]),

                    DatePicker::make('invoice_date')
                        ->label('Invoice date')
                        ->required(),

                    TextInput::make('sum_without_vat')
                        ->label('Sum without VAT')
                        ->numeric()
                        ->minValue(0)
                        ->step(0.01)
                        ->required(),

                    TextInput::make('vat')
                        ->label('VAT')
                        ->numeric()
                        ->minValue(0)
                        ->step(0.01)
                        ->required(),

                    TextInput::make('sum_inc_vat')
                        ->label('Sum inc. VAT')
                        ->numeric()
                        ->minValue(0)
                        ->step(0.01)
                        ->required(),

                    Select::make('currency')
                        ->label('Currency')
                        ->options(fn (Get $get): array => Currency::selectOptions(
                            is_string($get('currency') ?? null) ? (string) $get('currency') : null,
                        ))
                        ->default(Currency::defaultCode())
                        ->required()
                        ->searchable()
                        ->preload()
                        ->native(false),

                    Select::make('income_type_id')
                        ->label('Income type')
                        ->options(fn (): array => IncomeType::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->visible(fn (Get $get): bool => ! filter_var($get('is_own_account'), FILTER_VALIDATE_BOOLEAN)
                            && filter_var($get('is_income'), FILTER_VALIDATE_BOOLEAN)),

                    Select::make('expense_type_id')
                        ->label('Expense type')
                        ->options(fn (): array => ExpenseType::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->visible(fn (Get $get): bool => ! filter_var($get('is_own_account'), FILTER_VALIDATE_BOOLEAN)
                            && ! filter_var($get('is_income'), FILTER_VALIDATE_BOOLEAN)),

                    Placeholder::make('own_account_category')
                        ->label('Category')
                        ->content(Invoice::OWN_ACCOUNT_LABEL.' (neither income nor expense)')
                        ->visible(fn (Get $get): bool => filter_var($get('is_own_account'), FILTER_VALIDATE_BOOLEAN)),

                    TextInput::make('provider_company_id')
                        ->label('Company id')
                        ->maxLength(255),

                    TextInput::make('provider_company_vat')
                        ->label('VAT code')
                        ->maxLength(255),

                    TextInput::make('provider_company_email')
                        ->label('Email')
                        ->email()
                        ->maxLength(255),

                    TextInput::make('provider_company_phone')
                        ->label('Phone')
                        ->tel()
                        ->maxLength(255),

                    TextInput::make('provider_company_address')
                        ->label('Address')
                        ->maxLength(1000)
                        ->columnSpanFull(),

                    DatePicker::make('upload_date')
                        ->label('Upload date')
                        ->required(),

                    Select::make('uploaded_by')
                        ->label('Uploaded user')
                        ->options(fn (): array => User::optionsByFullName())
                        ->disabled()
                        ->dehydrated()
                        ->required(),
                ]),
            ])
            ->fillForm(function (array $arguments): array {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);

                return BankStatementInvoiceCreator::prefill($transaction);
            })
            ->action(function (array $data, array $arguments): void {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $this->clearConflictingDocumentLinks($transaction, keep: 'invoice');
                $transaction = $transaction->fresh() ?? $transaction;

                try {
                    $invoice = app(BankStatementInvoiceCreator::class)->create(
                        $transaction,
                        $data,
                        (int) (auth()->id() ?? 0),
                    );
                } catch (\Throwable $exception) {
                    $isDuplicate = str_contains(strtolower($exception->getMessage()), 'already exists');

                    $notification = Notification::make()
                        ->title($isDuplicate ? 'Invoice already exists' : 'Invoice was not created')
                        ->body($exception->getMessage());

                    if ($isDuplicate) {
                        $notification->warning();
                    } else {
                        $notification->danger();
                    }

                    $notification->send();

                    return;
                }

                Notification::make()
                    ->title('Invoice created and linked')
                    ->body(filled($invoice->invoice_number) ? $invoice->invoice_number : 'Invoice #'.$invoice->getKey())
                    ->success()
                    ->send();
            });
    }

    public function linkDocumentAction(): Action
    {
        return Action::make('linkDocument')
            ->modalHeading(function (array $arguments): string {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $label = trim(implode(' · ', array_filter([
                    optional($transaction->booking_date)->format('Y-m-d'),
                    $transaction->counterpart_name,
                    Money::format($transaction->amount),
                ])));
                $prefix = filter_var($arguments['appendInvoices'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    ? 'Add invoice(s)'
                    : 'Link document';

                return $label !== '' ? $prefix.' — '.$label : $prefix;
            })
            ->modalSubmitActionLabel('Link')
            ->modalCancelActionLabel('Cancel')
            ->modalWidth('xl')
            ->schema([
                Radio::make('document_type')
                    ->label('Document type')
                    ->options([
                        'invoice' => 'Invoice',
                        'contract' => 'Contract',
                        'payslip' => 'Payslip (DU)',
                        'business_trip' => 'Business trip (dienpinigiai)',
                        'report' => 'Payment report',
                        'document' => 'Other document',
                    ])
                    ->default('invoice')
                    ->required()
                    ->inline()
                    ->live()
                    ->columnSpanFull(),

                Select::make('invoice_ids')
                    ->label('Invoice(s)')
                    ->helperText('Search by number or company. You can select several invoices for one bank payment.')
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required(fn (Get $get): bool => $get('document_type') === 'invoice')
                    ->visible(fn (Get $get): bool => $get('document_type') === 'invoice')
                    ->options(function (): array {
                        $transactionId = $this->getMountedAction()?->getArguments()['transactionId'] ?? null;
                        $transaction = $this->resolveTransaction($transactionId);

                        return BankStatementInvoiceMatcher::pickerOptionsFor($transaction);
                    })
                    ->getSearchResultsUsing(fn (string $search): array => BankStatementInvoiceMatcher::searchInvoices($search))
                    ->getOptionLabelsUsing(function (array $values): array {
                        return Invoice::query()
                            ->with('contact')
                            ->whereIn('id', $values)
                            ->get()
                            ->mapWithKeys(fn (Invoice $invoice): array => [
                                $invoice->getKey() => BankStatementInvoiceMatcher::pickerLabel($invoice),
                            ])
                            ->all();
                    })
                    ->columnSpanFull(),

                Select::make('payment_id')
                    ->label('Contract / agreement')
                    ->helperText('Search by name or company. Amount-matching contracts are listed first.')
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required(fn (Get $get): bool => $get('document_type') === 'contract')
                    ->visible(fn (Get $get): bool => $get('document_type') === 'contract')
                    ->options(function (): array {
                        $transactionId = $this->getMountedAction()?->getArguments()['transactionId'] ?? null;
                        $transaction = $this->resolveTransaction($transactionId);

                        return BankStatementPaymentMatcher::pickerOptionsFor($transaction);
                    })
                    ->getSearchResultsUsing(fn (string $search): array => BankStatementPaymentMatcher::searchPayments($search))
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (! is_numeric($value)) {
                            return null;
                        }

                        $payment = Payment::query()->with('contact')->find((int) $value);

                        return $payment ? BankStatementPaymentMatcher::pickerLabel($payment) : null;
                    })
                    ->columnSpanFull(),

                Select::make('employee_monthly_payment_id')
                    ->label('Payslip / salary payment')
                    ->helperText('Search by employee name. Use this for DU remittances. VMI GPM (1311) → GPM313; VMI PVM (1001) → FR0600; Sodra (252) → SAM.')
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required(fn (Get $get): bool => $get('document_type') === 'payslip')
                    ->visible(fn (Get $get): bool => $get('document_type') === 'payslip')
                    ->options(function (): array {
                        $transactionId = $this->getMountedAction()?->getArguments()['transactionId'] ?? null;
                        $transaction = $this->resolveTransaction($transactionId);

                        return BankStatementSalaryMatcher::pickerOptionsFor($transaction);
                    })
                    ->getSearchResultsUsing(fn (string $search): array => BankStatementSalaryMatcher::searchPayments($search))
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (! is_numeric($value)) {
                            return null;
                        }

                        $payment = EmployeeMonthlyPayment::query()->with('employee')->find((int) $value);

                        return $payment ? BankStatementSalaryMatcher::pickerLabel($payment) : null;
                    })
                    ->columnSpanFull(),

                Select::make('business_trip_request_id')
                    ->label('Business trip')
                    ->helperText('Search by employee or destination. Matches dienpinigiai bank remittances.')
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required(fn (Get $get): bool => $get('document_type') === 'business_trip')
                    ->visible(fn (Get $get): bool => $get('document_type') === 'business_trip')
                    ->options(function (): array {
                        $transactionId = $this->getMountedAction()?->getArguments()['transactionId'] ?? null;
                        $transaction = $this->resolveTransaction($transactionId);

                        return BankStatementBusinessTripMatcher::pickerOptionsFor($transaction);
                    })
                    ->getSearchResultsUsing(fn (string $search): array => BankStatementBusinessTripMatcher::searchTrips($search))
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (! is_numeric($value)) {
                            return null;
                        }

                        $trip = BusinessTripRequest::query()->with('employee')->find((int) $value);

                        return $trip ? BankStatementBusinessTripMatcher::pickerLabel($trip) : null;
                    })
                    ->columnSpanFull(),

                Select::make('employee_payment_report_id')
                    ->label('Payment report')
                    ->helperText('Links the bank line to the signed payment report document.')
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required(fn (Get $get): bool => $get('document_type') === 'report')
                    ->visible(fn (Get $get): bool => $get('document_type') === 'report')
                    ->options(fn (): array => BankStatementDocumentMatcher::reportPickerOptions())
                    ->getSearchResultsUsing(fn (string $search): array => BankStatementDocumentMatcher::searchReports($search))
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (! is_numeric($value)) {
                            return null;
                        }

                        $report = EmployeePaymentReport::query()->with('document')->find((int) $value);

                        return $report ? BankStatementDocumentMatcher::reportLabel($report) : null;
                    })
                    ->columnSpanFull(),

                Select::make('document_id')
                    ->label('Document')
                    ->helperText('Any document from Documents (contracts, declarations, etc.).')
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required(fn (Get $get): bool => $get('document_type') === 'document')
                    ->visible(fn (Get $get): bool => $get('document_type') === 'document')
                    ->options(fn (): array => BankStatementDocumentMatcher::documentPickerOptions())
                    ->getSearchResultsUsing(fn (string $search): array => BankStatementDocumentMatcher::searchDocuments($search))
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (! is_numeric($value)) {
                            return null;
                        }

                        $document = Document::query()->with('documentType')->find((int) $value);

                        return $document ? BankStatementDocumentMatcher::documentLabel($document) : null;
                    })
                    ->columnSpanFull(),
            ])
            ->fillForm(function (array $arguments): array {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $type = $arguments['documentType'] ?? null;
                $append = filter_var($arguments['appendInvoices'] ?? false, FILTER_VALIDATE_BOOLEAN);

                if (! is_string($type) || $type === '') {
                    if (BankStatementDocumentMatcher::isVmiGpmTransfer($transaction)
                        || BankStatementDocumentMatcher::isSodraSamTransfer($transaction)
                        || BankStatementDocumentMatcher::isVmiPvmTransfer($transaction)) {
                        $type = 'document';
                    } elseif (BankStatementBusinessTripMatcher::isBusinessTripTransfer($transaction)) {
                        $type = 'business_trip';
                    } elseif (BankStatementSalaryMatcher::isSalaryTransfer($transaction)) {
                        $type = 'payslip';
                    } else {
                        $type = 'invoice';
                    }
                }

                if ($append) {
                    $type = 'invoice';
                }

                $suggestedInvoiceIds = [];
                if (! $append) {
                    $batch = BankStatementInvoiceMatcher::batchInvoicesFor($transaction);
                    if ($batch->isEmpty()) {
                        BankStatementInvoiceMatcher::suggestionFor($transaction);
                        $batch = BankStatementInvoiceMatcher::batchInvoicesFor($transaction);
                    }
                    $suggestedInvoiceIds = $batch->isNotEmpty()
                        ? $batch->map(fn (Invoice $invoice): int => (int) $invoice->getKey())->all()
                        : array_filter([
                            BankStatementInvoiceMatcher::suggestionFor($transaction)?->getKey(),
                        ]);
                }

                $suggestedDocument = null;
                if (! $append) {
                    $suggestedDocument = BankStatementDocumentMatcher::suggestionGpm313For($transaction)
                        ?? BankStatementDocumentMatcher::suggestionSamFor($transaction)
                        ?? BankStatementDocumentMatcher::suggestionFr0600For($transaction);
                }

                return [
                    'document_type' => $type,
                    'invoice_ids' => $suggestedInvoiceIds,
                    'payment_id' => $append ? null : BankStatementPaymentMatcher::suggestionFor($transaction)?->getKey(),
                    'employee_monthly_payment_id' => $append ? null : BankStatementSalaryMatcher::suggestionFor($transaction)?->getKey(),
                    'business_trip_request_id' => $append ? null : BankStatementBusinessTripMatcher::suggestionFor($transaction)?->getKey(),
                    'document_id' => $suggestedDocument?->getKey(),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $type = (string) ($data['document_type'] ?? '');

                try {
                    match ($type) {
                        'invoice' => $this->linkDocumentAsInvoice($transaction, $data, $arguments),
                        'contract' => $this->linkDocumentAsContract($transaction, $data),
                        'payslip' => $this->linkDocumentAsPayslip($transaction, $data),
                        'business_trip' => $this->linkDocumentAsBusinessTrip($transaction, $data),
                        'report' => $this->linkDocumentAsReport($transaction, $data),
                        'document' => $this->linkDocumentAsDocument($transaction, $data),
                        default => throw new \RuntimeException('Select a document type.'),
                    };
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title('Document was not linked')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $arguments
     */
    private function linkDocumentAsInvoice(BankStatementTransaction $transaction, array $data, array $arguments = []): void
    {
        $append = filter_var($arguments['appendInvoices'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (! $append) {
            $this->clearConflictingDocumentLinks($transaction, keep: 'invoice');
        }

        $ids = collect($data['invoice_ids'] ?? [])
            ->filter(fn (mixed $value): bool => is_numeric($value))
            ->map(fn (mixed $value): int => (int) $value)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            throw new \RuntimeException('Select at least one invoice.');
        }

        $invoices = Invoice::query()->whereIn('id', $ids->all())->get();
        if ($invoices->count() !== $ids->count()) {
            throw new \RuntimeException('Invoice not found.');
        }

        $ordered = $ids
            ->map(fn (int $id): ?Invoice => $invoices->firstWhere('id', $id))
            ->filter()
            ->values();

        BankStatementInvoiceMatcher::linkMany($transaction, $ordered, append: $append);

        $numbers = $ordered->map(fn (Invoice $invoice): string => $invoice->displayNumber())->implode(', ');

        Notification::make()
            ->title($append
                ? ($ordered->count() > 1 ? 'Invoices added' : 'Invoice added')
                : ($ordered->count() > 1 ? 'Invoices linked' : 'Invoice linked'))
            ->body($numbers)
            ->success()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function linkDocumentAsContract(BankStatementTransaction $transaction, array $data): void
    {
        $this->clearConflictingDocumentLinks($transaction, keep: 'contract');

        $payment = Payment::query()->find($data['payment_id'] ?? null);
        if ($payment === null) {
            throw new \RuntimeException('Contract not found.');
        }

        BankStatementPaymentMatcher::link($transaction, $payment);

        Notification::make()
            ->title('Contract linked')
            ->body($payment->name)
            ->success()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function linkDocumentAsPayslip(BankStatementTransaction $transaction, array $data): void
    {
        $this->clearConflictingDocumentLinks($transaction, keep: 'payslip');

        $payment = EmployeeMonthlyPayment::query()->find($data['employee_monthly_payment_id'] ?? null);
        if ($payment === null) {
            throw new \RuntimeException('Salary payment not found.');
        }

        BankStatementSalaryMatcher::link($transaction, $payment);

        Notification::make()
            ->title('Payslip linked')
            ->body(BankStatementSalaryMatcher::pickerLabel($payment))
            ->success()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function linkDocumentAsBusinessTrip(BankStatementTransaction $transaction, array $data): void
    {
        $this->clearConflictingDocumentLinks($transaction, keep: 'business_trip');

        $trip = BusinessTripRequest::query()->find($data['business_trip_request_id'] ?? null);
        if ($trip === null) {
            throw new \RuntimeException('Business trip not found.');
        }

        BankStatementBusinessTripMatcher::link($transaction, $trip);

        Notification::make()
            ->title('Business trip linked')
            ->body(BankStatementBusinessTripMatcher::pickerLabel($trip))
            ->success()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function linkDocumentAsReport(BankStatementTransaction $transaction, array $data): void
    {
        $this->clearConflictingDocumentLinks($transaction, keep: 'document');

        $report = EmployeePaymentReport::query()->find($data['employee_payment_report_id'] ?? null);
        if ($report === null) {
            throw new \RuntimeException('Payment report not found.');
        }

        $document = BankStatementDocumentMatcher::documentFromReport($report);
        BankStatementDocumentMatcher::link($transaction, $document);

        Notification::make()
            ->title('Payment report linked')
            ->body(BankStatementDocumentMatcher::reportLabel($report))
            ->success()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function linkDocumentAsDocument(BankStatementTransaction $transaction, array $data): void
    {
        $this->clearConflictingDocumentLinks($transaction, keep: 'document');

        $document = Document::query()->find($data['document_id'] ?? null);
        if ($document === null) {
            throw new \RuntimeException('Document not found.');
        }

        BankStatementDocumentMatcher::link($transaction, $document);

        Notification::make()
            ->title('Document linked')
            ->body(BankStatementDocumentMatcher::documentLabel($document))
            ->success()
            ->send();
    }

    private function clearConflictingDocumentLinks(BankStatementTransaction $transaction, string $keep): void
    {
        if (
            (bool) $transaction->no_document_needed
            || (bool) $transaction->is_refund
            || (bool) $transaction->is_historical
        ) {
            $transaction->forceFill([
                'no_document_needed' => false,
                'is_refund' => false,
                'is_historical' => false,
            ])->save();
        }

        if ($keep !== 'invoice') {
            BankStatementInvoiceMatcher::unlink($transaction);
            $transaction->refresh();
        }

        if ($keep !== 'contract') {
            BankStatementPaymentMatcher::unlink($transaction);
            $transaction->refresh();
        }

        if ($keep !== 'payslip') {
            BankStatementSalaryMatcher::unlink($transaction);
            $transaction->refresh();
        }

        if ($keep !== 'business_trip') {
            BankStatementBusinessTripMatcher::unlink($transaction);
            $transaction->refresh();
        }

        if ($keep !== 'document') {
            BankStatementDocumentMatcher::unlink($transaction);
            $transaction->refresh();
        }
    }

    public function linkExistingInvoiceAction(): Action
    {
        return Action::make('linkExistingInvoice')
            ->modalHeading(function (array $arguments): string {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $label = trim(implode(' · ', array_filter([
                    optional($transaction->booking_date)->format('Y-m-d'),
                    $transaction->counterpart_name,
                    Money::format($transaction->amount),
                ])));

                return $label !== '' ? 'Link invoice(s) — '.$label : 'Link invoice(s)';
            })
            ->modalSubmitActionLabel('Link')
            ->modalCancelActionLabel('Cancel')
            ->modalWidth('xl')
            ->schema([
                Select::make('invoice_ids')
                    ->label('Invoices')
                    ->helperText('Select one or more invoices. For several, their outstanding totals must match the payment. Search by number, company, or amount.')
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false)
                    ->options(function (): array {
                        $transactionId = $this->getMountedAction()?->getArguments()['transactionId'] ?? null;
                        $transaction = $this->resolveTransaction($transactionId);

                        return BankStatementInvoiceMatcher::pickerOptionsFor($transaction);
                    })
                    ->getSearchResultsUsing(fn (string $search): array => BankStatementInvoiceMatcher::searchInvoices($search))
                    ->getOptionLabelsUsing(function (array $values): array {
                        $ids = collect($values)
                            ->filter(fn (mixed $value): bool => is_numeric($value))
                            ->map(fn (mixed $value): int => (int) $value)
                            ->all();

                        if ($ids === []) {
                            return [];
                        }

                        return Invoice::query()
                            ->with('contact')
                            ->whereIn('id', $ids)
                            ->get()
                            ->mapWithKeys(fn (Invoice $invoice): array => [
                                $invoice->getKey() => BankStatementInvoiceMatcher::pickerLabel($invoice),
                            ])
                            ->all();
                    })
                    ->columnSpanFull(),
            ])
            ->fillForm(function (array $arguments): array {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $suggestions = BankStatementInvoiceMatcher::suggestFor(collect([$transaction]));
                $suggested = $suggestions->get($transaction->getKey());
                $batch = BankStatementInvoiceMatcher::batchInvoicesFor($transaction);

                if ($batch->count() >= 2) {
                    return [
                        'invoice_ids' => $batch
                            ->map(fn (Invoice $invoice): int => (int) $invoice->getKey())
                            ->values()
                            ->all(),
                    ];
                }

                return [
                    'invoice_ids' => $suggested !== null ? [(int) $suggested->getKey()] : [],
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $ids = collect($data['invoice_ids'] ?? [])
                    ->filter(fn (mixed $value): bool => is_numeric($value))
                    ->map(fn (mixed $value): int => (int) $value)
                    ->unique()
                    ->values();

                if ($ids->isEmpty()) {
                    Notification::make()
                        ->title('Select at least one invoice')
                        ->danger()
                        ->send();

                    return;
                }

                $invoices = Invoice::query()
                    ->whereIn('id', $ids->all())
                    ->get();

                if ($invoices->count() !== $ids->count()) {
                    Notification::make()
                        ->title('Invoice not found')
                        ->danger()
                        ->send();

                    return;
                }

                // Preserve picker order for stable primary selection when amounts tie.
                $ordered = $ids
                    ->map(fn (int $id): ?Invoice => $invoices->firstWhere('id', $id))
                    ->filter()
                    ->values();

                try {
                    BankStatementInvoiceMatcher::linkMany($transaction, $ordered);
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title('Invoice(s) were not linked')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                $numbers = $ordered->map(fn (Invoice $invoice): string => $invoice->displayNumber())->implode(', ');

                Notification::make()
                    ->title($ordered->count() > 1 ? 'Invoices linked' : 'Invoice linked')
                    ->body($numbers)
                    ->success()
                    ->send();
            });
    }

    public function linkExistingPaymentAction(): Action
    {
        return Action::make('linkExistingPayment')
            ->modalHeading(function (array $arguments): string {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $label = trim(implode(' · ', array_filter([
                    optional($transaction->booking_date)->format('Y-m-d'),
                    $transaction->counterpart_name,
                    Money::format($transaction->amount),
                ])));

                return $label !== '' ? 'Link contract — '.$label : 'Link contract';
            })
            ->modalSubmitActionLabel('Link contract')
            ->modalCancelActionLabel('Cancel')
            ->modalWidth('xl')
            ->schema([
                Select::make('payment_id')
                    ->label('Contract / agreement')
                    ->helperText('Search by name or company. Amount-matching contracts are listed first.')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false)
                    ->options(function (): array {
                        $transactionId = $this->getMountedAction()?->getArguments()['transactionId'] ?? null;
                        $transaction = $this->resolveTransaction($transactionId);

                        return BankStatementPaymentMatcher::pickerOptionsFor($transaction);
                    })
                    ->getSearchResultsUsing(fn (string $search): array => BankStatementPaymentMatcher::searchPayments($search))
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (! is_numeric($value)) {
                            return null;
                        }

                        $payment = Payment::query()->with('contact')->find((int) $value);

                        return $payment ? BankStatementPaymentMatcher::pickerLabel($payment) : null;
                    })
                    ->columnSpanFull(),
            ])
            ->fillForm(function (array $arguments): array {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);

                return [
                    'payment_id' => BankStatementPaymentMatcher::suggestionFor($transaction)?->getKey(),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $payment = Payment::query()->find($data['payment_id'] ?? null);

                if ($payment === null) {
                    Notification::make()
                        ->title('Contract not found')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    BankStatementPaymentMatcher::link($transaction, $payment);
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title('Contract was not linked')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Contract linked')
                    ->body($payment->name)
                    ->success()
                    ->send();
            });
    }

    public function linkExistingSalaryPaymentAction(): Action
    {
        return Action::make('linkExistingSalaryPayment')
            ->modalHeading(function (array $arguments): string {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $label = trim(implode(' · ', array_filter([
                    optional($transaction->booking_date)->format('Y-m-d'),
                    $transaction->counterpart_name,
                    Money::format($transaction->amount),
                ])));

                return $label !== '' ? 'Link salary payment — '.$label : 'Link salary payment';
            })
            ->modalSubmitActionLabel('Link payslip')
            ->modalCancelActionLabel('Cancel')
            ->modalWidth('xl')
            ->schema([
                Select::make('employee_monthly_payment_id')
                    ->label('Salary payment')
                    ->helperText('Search by employee name. Matching DU payments from nearby dates are listed first.')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false)
                    ->options(function (): array {
                        $transactionId = $this->getMountedAction()?->getArguments()['transactionId'] ?? null;
                        $transaction = $this->resolveTransaction($transactionId);

                        return BankStatementSalaryMatcher::pickerOptionsFor($transaction);
                    })
                    ->getSearchResultsUsing(fn (string $search): array => BankStatementSalaryMatcher::searchPayments($search))
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (! is_numeric($value)) {
                            return null;
                        }

                        $payment = EmployeeMonthlyPayment::query()->with('employee')->find((int) $value);

                        return $payment ? BankStatementSalaryMatcher::pickerLabel($payment) : null;
                    })
                    ->columnSpanFull(),
            ])
            ->fillForm(function (array $arguments): array {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);

                return [
                    'employee_monthly_payment_id' => BankStatementSalaryMatcher::suggestionFor($transaction)?->getKey(),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $transaction = $this->resolveTransaction($arguments['transactionId'] ?? null);
                $payment = EmployeeMonthlyPayment::query()->find($data['employee_monthly_payment_id'] ?? null);

                if ($payment === null) {
                    Notification::make()
                        ->title('Salary payment not found')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    BankStatementSalaryMatcher::link($transaction, $payment);
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title('Salary payment was not linked')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Salary payment linked')
                    ->body(BankStatementSalaryMatcher::pickerLabel($payment))
                    ->success()
                    ->send();
            });
    }

    public function confirmSuggestedInvoice(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $invoice = BankStatementInvoiceMatcher::suggestionFor($transaction);

        if ($invoice === null) {
            Notification::make()
                ->title('No matching invoice to confirm')
                ->body('The suggestion is no longer available. Link an existing invoice or create a new one.')
                ->warning()
                ->send();

            return;
        }

        try {
            BankStatementInvoiceMatcher::link($transaction, $invoice);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Invoice was not linked')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $linkedCount = $transaction->fresh()?->invoices()->count() ?? 1;

        Notification::make()
            ->title($linkedCount > 1 ? 'Invoices linked' : 'Invoice linked')
            ->body($linkedCount > 1
                ? $linkedCount.' invoices · '.$this->formatMoney((float) $transaction->amount)
                : $invoice->displayNumber())
            ->success()
            ->send();
    }

    public function dismissSuggestedInvoice(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);

        // Refresh matcher state for this line so batch + alternatives are available.
        $primary = BankStatementInvoiceMatcher::suggestionFor($transaction);

        $ids = array_values(array_unique(array_filter([
            ...BankStatementInvoiceMatcher::batchInvoiceIdsFor($transaction),
            ...BankStatementInvoiceMatcher::alternativeInvoiceIdsFor($transaction),
            (int) ($primary?->getKey() ?? 0),
        ])));

        if ($ids === []) {
            Notification::make()
                ->title('Nothing to dismiss')
                ->body('No invoice suggestion is currently shown for this payment.')
                ->warning()
                ->send();

            return;
        }

        $transaction->dismissInvoiceSuggestions($ids);

        Notification::make()
            ->title('Suggestion dismissed')
            ->body('Link a document manually, or create a new invoice.')
            ->success()
            ->send();
    }

    public function confirmSuggestedPayment(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $payment = BankStatementPaymentMatcher::suggestionFor($transaction);

        if ($payment === null) {
            Notification::make()
                ->title('No matching contract to confirm')
                ->body('The suggestion is no longer available. Link an existing contract or invoice.')
                ->warning()
                ->send();

            return;
        }

        try {
            BankStatementPaymentMatcher::link($transaction, $payment);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Contract was not linked')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Contract linked')
            ->body($payment->name)
            ->success()
            ->send();
    }

    public function confirmSuggestedSalaryPayment(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $payment = BankStatementSalaryMatcher::suggestionFor($transaction);

        if ($payment === null) {
            Notification::make()
                ->title('No matching salary payment to confirm')
                ->body('The suggestion is no longer available. Link an existing salary payment from Payments.')
                ->warning()
                ->send();

            return;
        }

        try {
            BankStatementSalaryMatcher::link($transaction, $payment);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Salary payment was not linked')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Salary payment linked')
            ->body(BankStatementSalaryMatcher::pickerLabel($payment))
            ->success()
            ->send();
    }

    public function confirmSuggestedBusinessTrip(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $trip = BankStatementBusinessTripMatcher::suggestionFor($transaction);

        if ($trip === null) {
            Notification::make()
                ->title('No matching business trip to confirm')
                ->body('The suggestion is no longer available. Link an existing trip from Documents.')
                ->warning()
                ->send();

            return;
        }

        try {
            BankStatementBusinessTripMatcher::link($transaction, $trip);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Business trip was not linked')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Business trip linked')
            ->body(BankStatementBusinessTripMatcher::pickerLabel($trip))
            ->success()
            ->send();
    }

    public function confirmAllSuggestedInvoices(string $monthKey): void
    {
        $transactions = BankStatementTransaction::query()
            ->where('month_key', $monthKey)
            ->withoutLinkedDocument()
            ->where('no_document_needed', false)
            ->where('is_historical', false)
            ->get();

        $linked = $this->linkSuggestedMatches($transactions);

        if ($linked === 0) {
            Notification::make()
                ->title('Nothing was linked')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Suggested links saved')
            ->body($linked.' payment(s) linked.')
            ->success()
            ->send();
    }

    public function scanSuggestedLinks(): void
    {
        // Matching is expensive — only run it when the user asks (not on every page load).
        // getMonthGroups() computes suggestions when link_status is "suggested".
        $nextFilters = [
            ...($this->filters ?? []),
            'link_status' => 'suggested',
        ];
        $this->filters = $nextFilters;
        $this->filtersForm->fill($nextFilters);

        $rows = $this->getMonthGroups()->flatten(1);
        $invoiceCount = $rows->filter(fn (BankStatementTransaction $row): bool => $row->suggestedInvoice !== null)->count();
        $paymentCount = $rows->filter(fn (BankStatementTransaction $row): bool => $row->suggestedPayment !== null)->count();
        $salaryCount = $rows->filter(fn (BankStatementTransaction $row): bool => $row->suggestedSalaryPayment !== null)->count();
        $tripCount = $rows->filter(fn (BankStatementTransaction $row): bool => $row->suggestedBusinessTrip !== null)->count();
        $total = $invoiceCount + $paymentCount + $salaryCount + $tripCount;

        if ($total === 0) {
            $cleared = [
                ...($this->filters ?? []),
                'link_status' => null,
            ];
            $this->filters = $cleared;
            $this->filtersForm->fill($cleared);

            Notification::make()
                ->title('No suggested links found')
                ->body('No confident invoice, contract, salary, or business-trip matches for the current filters.')
                ->warning()
                ->send();

            return;
        }

        $parts = [];
        if ($invoiceCount > 0) {
            $parts[] = $invoiceCount.' invoice'.($invoiceCount === 1 ? '' : 's');
        }
        if ($paymentCount > 0) {
            $parts[] = $paymentCount.' contract'.($paymentCount === 1 ? '' : 's');
        }
        if ($salaryCount > 0) {
            $parts[] = $salaryCount.' salary payment'.($salaryCount === 1 ? '' : 's');
        }
        if ($tripCount > 0) {
            $parts[] = $tripCount.' business trip'.($tripCount === 1 ? '' : 's');
        }

        Notification::make()
            ->title('Suggested links ready')
            ->body('Found '.implode(' and ', $parts).'. Review each row or use Confirm all suggested.')
            ->success()
            ->send();
    }

    public function confirmAllSuggestedLinks(): void
    {
        $groups = $this->getMonthGroups();
        $candidates = $groups
            ->flatten(1)
            ->filter(fn (BankStatementTransaction $row): bool => ! $row->isResolved()
                && ($row->relationLoaded('suggestedInvoice') && $row->getRelation('suggestedInvoice') !== null
                    || $row->relationLoaded('suggestedPayment') && $row->getRelation('suggestedPayment') !== null
                    || $row->relationLoaded('suggestedSalaryPayment') && $row->getRelation('suggestedSalaryPayment') !== null
                    || $row->relationLoaded('suggestedBusinessTrip') && $row->getRelation('suggestedBusinessTrip') !== null))
            ->values();

        if ($candidates->isEmpty()) {
            // Fall back to a fresh scan of unlinked lines under current filters.
            $query = BankStatementTransaction::query()
                ->withoutLinkedDocument()
                ->where('no_document_needed', false)
                ->where('is_historical', false);
            $this->applyFilters($query);
            $candidates = $query->get();
        }

        $linked = $this->linkSuggestedMatches($candidates);

        if ($linked === 0) {
            Notification::make()
                ->title('Nothing was linked')
                ->body('Run Scan for links first, or confirm suggestions one by one.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Suggested links saved')
            ->body($linked.' payment(s) linked.')
            ->success()
            ->send();
    }

    /**
     * @param  Collection<int, BankStatementTransaction>  $transactions
     */
    private function linkSuggestedMatches(Collection $transactions): int
    {
        $transactions = $transactions
            ->filter(fn (BankStatementTransaction $row): bool => ! $row->isResolved())
            ->values();

        if ($transactions->isEmpty()) {
            return 0;
        }

        $invoiceSuggestions = BankStatementInvoiceMatcher::suggestFor($transactions);
        $linked = 0;

        foreach ($invoiceSuggestions as $transactionId => $invoice) {
            $transaction = $transactions->firstWhere('id', $transactionId);
            if ($transaction === null || $transaction->isResolved()) {
                continue;
            }

            if ($transaction->hasDismissedInvoiceSuggestion((int) $invoice->getKey())) {
                continue;
            }

            try {
                BankStatementInvoiceMatcher::link($transaction, $invoice);
                $transaction->invoice_id = $invoice->getKey();
                $linked++;
            } catch (\Throwable) {
                continue;
            }
        }

        $stillUnlinked = $transactions->filter(fn (BankStatementTransaction $row): bool => ! $row->isResolved())->values();
        $paymentSuggestions = BankStatementPaymentMatcher::suggestFor($stillUnlinked);

        foreach ($paymentSuggestions as $transactionId => $payment) {
            $transaction = $transactions->firstWhere('id', $transactionId);
            if ($transaction === null || $transaction->isResolved()) {
                continue;
            }

            try {
                BankStatementPaymentMatcher::link($transaction, $payment);
                $transaction->payment_id = $payment->getKey();
                $linked++;
            } catch (\Throwable) {
                continue;
            }
        }

        $stillUnlinked = $transactions->filter(fn (BankStatementTransaction $row): bool => ! $row->isResolved())->values();
        $salarySuggestions = BankStatementSalaryMatcher::suggestFor($stillUnlinked);

        foreach ($salarySuggestions as $transactionId => $salaryPayment) {
            $transaction = $transactions->firstWhere('id', $transactionId);
            if ($transaction === null || $transaction->isResolved()) {
                continue;
            }

            try {
                BankStatementSalaryMatcher::link($transaction, $salaryPayment);
                $transaction->employee_monthly_payment_id = $salaryPayment->getKey();
                $linked++;
            } catch (\Throwable) {
                continue;
            }
        }

        $stillUnlinked = $transactions->filter(fn (BankStatementTransaction $row): bool => ! $row->isResolved())->values();
        $tripSuggestions = BankStatementBusinessTripMatcher::suggestFor($stillUnlinked);

        foreach ($tripSuggestions as $transactionId => $trip) {
            $transaction = $transactions->firstWhere('id', $transactionId);
            if ($transaction === null || $transaction->isResolved()) {
                continue;
            }

            try {
                BankStatementBusinessTripMatcher::link($transaction, $trip);
                $transaction->business_trip_request_id = $trip->getKey();
                $linked++;
            } catch (\Throwable) {
                continue;
            }
        }

        return $linked;
    }

    public function unlink(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $wasInvoice = (bool) $transaction->invoice_id || $transaction->invoices()->exists();
        $wasSalary = (bool) $transaction->employee_monthly_payment_id;
        $wasBusinessTrip = (bool) $transaction->business_trip_request_id;
        $wasDocument = (bool) $transaction->document_id;
        BankStatementInvoiceMatcher::unlink($transaction);
        BankStatementPaymentMatcher::unlink($transaction->fresh() ?? $transaction);
        BankStatementSalaryMatcher::unlink($transaction->fresh() ?? $transaction);
        BankStatementBusinessTripMatcher::unlink($transaction->fresh() ?? $transaction);
        BankStatementDocumentMatcher::unlink($transaction->fresh() ?? $transaction);

        $title = 'Contract unlinked';
        if ($wasInvoice) {
            $title = 'Invoice unlinked';
        } elseif ($wasSalary) {
            $title = 'Salary payment unlinked';
        } elseif ($wasBusinessTrip) {
            $title = 'Business trip unlinked';
        } elseif ($wasDocument) {
            $title = 'Document unlinked';
        }

        Notification::make()
            ->title($title)
            ->success()
            ->send();
    }

    public function unlinkInvoice(int $transactionId, int $invoiceId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $invoice = Invoice::query()->findOrFail($invoiceId);

        BankStatementInvoiceMatcher::unlinkInvoice($transaction, $invoice);

        Notification::make()
            ->title('Invoice unlinked')
            ->body($invoice->displayNumber())
            ->success()
            ->send();
    }

    public function markNoDocumentNeeded(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);

        if ($transaction->isLinked()) {
            Notification::make()
                ->title('Unlink the document first')
                ->warning()
                ->send();

            return;
        }

        $transaction->update([
            'no_document_needed' => true,
            'is_historical' => false,
            'is_refund' => false,
        ]);

        Notification::make()
            ->title('Marked as no invoice needed')
            ->success()
            ->send();
    }

    public function clearNoDocumentNeeded(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $transaction->update([
            'no_document_needed' => false,
            'is_refund' => false,
        ]);

        Notification::make()
            ->title('Mark removed')
            ->success()
            ->send();
    }

    public function markHistorical(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);

        if ($transaction->isLinked()) {
            Notification::make()
                ->title('Unlink the document first')
                ->warning()
                ->send();

            return;
        }

        $transaction->update([
            'is_historical' => true,
            'is_refund' => false,
            'no_document_needed' => false,
        ]);

        Notification::make()
            ->title('Marked as historical data')
            ->body('Kept on the statement; no invoice linking required.')
            ->success()
            ->send();
    }

    public function clearHistorical(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $transaction->update(['is_historical' => false]);

        Notification::make()
            ->title('Historical mark removed')
            ->success()
            ->send();
    }

    public function markAsRefunded(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);

        if ($transaction->isLinked()) {
            BankStatementInvoiceMatcher::unlink($transaction);
            BankStatementPaymentMatcher::unlink($transaction->fresh() ?? $transaction);
            BankStatementSalaryMatcher::unlink($transaction->fresh() ?? $transaction);
            BankStatementBusinessTripMatcher::unlink($transaction->fresh() ?? $transaction);
            BankStatementDocumentMatcher::unlink($transaction->fresh() ?? $transaction);
            $transaction = $transaction->fresh() ?? $transaction;
        }

        $transaction->update([
            'is_refund' => true,
            'no_document_needed' => true,
            'is_historical' => false,
            'overpayment_refunded' => false,
        ]);

        Notification::make()
            ->title('Marked as refunded')
            ->body('No document needed.')
            ->success()
            ->send();
    }

    public function markOverpaymentRefunded(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $summary = $transaction->settlementSummary();

        if (($summary['status'] ?? null) !== 'overpaid' && ! (bool) $transaction->overpayment_refunded) {
            Notification::make()
                ->title('No overpayment to settle')
                ->body('Link invoices that leave an overpayment first, or use Refunded to mark the whole payment.')
                ->warning()
                ->send();

            return;
        }

        $transaction->update([
            'overpayment_refunded' => true,
            'is_refund' => false,
            'no_document_needed' => false,
        ]);

        Notification::make()
            ->title('Overpayment marked as refunded')
            ->body('Invoice links kept. Status is Settled.')
            ->success()
            ->send();
    }

    public function clearOverpaymentRefunded(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $transaction->update([
            'overpayment_refunded' => false,
        ]);

        Notification::make()
            ->title('Overpayment refund mark removed')
            ->success()
            ->send();
    }

    public function clearRefunded(int $transactionId): void
    {
        $transaction = $this->resolveTransaction($transactionId);
        $transaction->update([
            'is_refund' => false,
            'no_document_needed' => false,
        ]);

        Notification::make()
            ->title('Refunded mark removed')
            ->success()
            ->send();
    }

    public function linkedDocumentDate(BankStatementTransaction $transaction): ?string
    {
        if ($transaction->invoice?->invoice_date) {
            return $transaction->invoice->invoice_date->format('Y-m-d');
        }

        if ($transaction->payment) {
            return BankStatementPaymentMatcher::closestOccurrence($transaction, $transaction->payment)?->format('Y-m-d');
        }

        if ($transaction->employeeMonthlyPayment?->payment_date) {
            return $transaction->employeeMonthlyPayment->payment_date->format('Y-m-d');
        }

        if ($transaction->document?->document_date) {
            return $transaction->document->document_date->format('Y-m-d');
        }

        return null;
    }

    public function contractUrl(Payment $payment): string
    {
        return $payment->firstDocumentUrl() ?? PaymentResource::getUrl('edit', ['record' => $payment]);
    }

    public function invoiceEditUrl(Invoice $invoice): string
    {
        return Invoices::getUrl([
            'edit_invoice' => $invoice->getKey(),
            'filters' => [
                'month' => 'any',
                'invoice_number' => filled($invoice->invoice_number)
                    ? (string) $invoice->invoice_number
                    : (string) $invoice->getKey(),
            ],
        ]);
    }

    public function invoiceQuickViewAction(): Action
    {
        return Action::make('invoiceQuickView')
            ->modalHeading(function (array $arguments): string {
                $invoice = $this->resolveInvoiceForQuickView($arguments['invoiceId'] ?? null);

                return 'Invoice'.(filled($invoice->invoice_number) ? ' '.$invoice->invoice_number : ' #'.$invoice->getKey());
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalWidth('5xl')
            ->extraModalFooterActions(function (array $arguments): array {
                $invoice = $this->resolveInvoiceForQuickView($arguments['invoiceId'] ?? null);
                $actions = [];

                $actions[] = Action::make('editFromQuickView')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil-square')
                    ->color('primary')
                    ->action(function () use ($invoice): void {
                        $this->replaceMountedAction('invoiceDetails', [
                            'invoiceId' => $invoice->getKey(),
                        ]);
                    });

                $pdfUrl = $invoice->primarySharepointUrl();
                if (filled($pdfUrl)) {
                    $actions[] = Action::make('openSharepointFromQuickView')
                        ->label('SharePoint')
                        ->icon('heroicon-o-document-text')
                        ->url((string) $pdfUrl)
                        ->openUrlInNewTab();
                }

                if (filled($invoice->order_id)) {
                    $actions[] = Action::make('openOrderFromQuickView')
                        ->label('Order')
                        ->icon('heroicon-o-shopping-bag')
                        ->url(OrderResource::getUrl('edit', ['record' => $invoice->order_id]))
                        ->openUrlInNewTab();
                }

                $actions[] = Action::make('openInInvoicesFromQuickView')
                    ->label('Open in Invoices')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url($this->invoiceEditUrl($invoice))
                    ->openUrlInNewTab();

                return $actions;
            })
            ->modalContent(function (array $arguments): HtmlString {
                $invoice = $this->resolveInvoiceForQuickView($arguments['invoiceId'] ?? null);
                $invoice->loadMissing([
                    'contact',
                    'vatRate',
                    'incomeType',
                    'expenseType',
                    'order.user',
                    'order.orderItems.product.color.collection',
                    'order.package',
                ]);

                return new HtmlString(
                    view('filament.admin.components.invoice-quick-view', [
                        'invoice' => $invoice,
                    ])->render()
                );
            });
    }

    public function invoiceDetailsAction(): Action
    {
        return Action::make('invoiceDetails')
            ->modalHeading(function (array $arguments): string {
                $invoice = $this->resolveInvoiceForQuickView($arguments['invoiceId'] ?? null);

                return 'Edit invoice'.(filled($invoice->invoice_number) ? ' — '.$invoice->invoice_number : ' #'.$invoice->getKey());
            })
            ->modalSubmitActionLabel(function (array $arguments): string {
                $invoice = $this->resolveInvoiceForQuickView($arguments['invoiceId'] ?? null);

                return $invoice->isDraft() ? 'Confirm & publish' : 'Save';
            })
            ->modalCancelActionLabel('Cancel')
            ->modalWidth('5xl')
            ->extraModalFooterActions(function (array $arguments): array {
                $invoice = $this->resolveInvoiceForQuickView($arguments['invoiceId'] ?? null);
                $actions = [];

                $fileUrl = $invoice->primarySharepointUrl();
                if (filled($fileUrl)) {
                    $actions[] = Action::make('openSharepointFromEdit')
                        ->label('Open on SharePoint')
                        ->icon('heroicon-o-document-text')
                        ->url((string) $fileUrl)
                        ->openUrlInNewTab();
                }

                $actions[] = Action::make('openInInvoicesFromEdit')
                    ->label('Open in Invoices')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url($this->invoiceEditUrl($invoice))
                    ->openUrlInNewTab();

                return $actions;
            })
            ->schema([
                Section::make('Assignment')
                    ->description('Who the invoice belongs to.')
                    ->schema([
                        Select::make('contact_id')
                            ->label('Company / supplier')
                            ->options(fn (): array => Contact::query()->orderBy('company_name')->pluck('company_name', 'id')->all())
                            ->searchable()
                            ->preload()
                            ->required()
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                $contact = Contact::query()->find($state);
                                $set('private_provider', (bool) ($contact?->private_provider));
                                $defaultCategory = $contact?->defaultFinanceTypeValue();
                                if ($defaultCategory !== null) {
                                    $set('finance_type', $defaultCategory);
                                }
                            }),
                    ])
                    ->columnSpanFull(),

                Section::make('Invoice')
                    ->description('Number, date, and amounts.')
                    ->schema([
                        TextInput::make('invoice_number')
                            ->label('Invoice no')
                            ->maxLength(255),

                        DatePicker::make('invoice_date')
                            ->label('Invoice date')
                            ->required()
                            ->native(false),

                        TextInput::make('sum_without_vat')
                            ->label('Sum without VAT')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->required(),

                        TextInput::make('vat')
                            ->label('VAT')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->required(),

                        TextInput::make('deductible_vat')
                            ->label('Deductible VAT')
                            ->helperText('Defaults to VAT; change for FR0600 atskaitomas PVM.')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->required(),

                        TextInput::make('sum_inc_vat')
                            ->label('Sum inc. VAT')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->required(),

                        Select::make('currency')
                            ->label('Currency')
                            ->options(fn (Get $get): array => Currency::selectOptions(
                                is_string($get('currency') ?? null) ? (string) $get('currency') : null,
                            ))
                            ->required()
                            ->searchable()
                            ->preload()
                            ->native(false),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),

                Section::make('Payment')
                    ->description('Due term and settlement.')
                    ->schema([
                        TextInput::make('payment_term')
                            ->label('Payment term')
                            ->numeric()
                            ->minValue(0)
                            ->suffix('days'),

                        TextInput::make('paid_amount')
                            ->label('Paid amount')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01),

                        Checkbox::make('paid')
                            ->label('Paid in full')
                            ->inline(false),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),

                Section::make('Classification')
                    ->description('Finance category and notes.')
                    ->schema([
                        Select::make('finance_type')
                            ->label('Category')
                            ->options(fn (): array => Invoice::financeCategorySelectOptions())
                            ->searchable()
                            ->preload()
                            ->native(false),

                        Checkbox::make('private_provider')
                            ->label('Private provider (GPM312)')
                            ->inline(false),

                        Textarea::make('comment')
                            ->label('Comment')
                            ->rows(2)
                            ->maxLength(1000)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ])
            ->fillForm(function (array $arguments): array {
                $invoice = $this->resolveInvoiceForQuickView($arguments['invoiceId'] ?? null);

                return [
                    'contact_id' => $invoice->contact_id,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_date' => optional($invoice->invoice_date)?->toDateString(),
                    'sum_without_vat' => (float) $invoice->sum_without_vat,
                    'vat' => (float) $invoice->vat,
                    'deductible_vat' => $invoice->deductibleVatAmount(),
                    'sum_inc_vat' => (float) $invoice->sum_inc_vat,
                    'currency' => $invoice->currencyCode(),
                    'payment_term' => $invoice->payment_term,
                    'paid_amount' => (float) $invoice->paid_amount,
                    'paid' => (bool) $invoice->paid,
                    'finance_type' => $invoice->storedFinanceTypeValue(),
                    'private_provider' => (bool) $invoice->private_provider,
                    'comment' => $invoice->comment,
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $invoice = $this->resolveInvoiceForQuickView($arguments['invoiceId'] ?? null);
                $wasDraft = $invoice->isDraft();
                $published = false;

                $invoiceNumber = filled($data['invoice_number'] ?? null) ? trim((string) $data['invoice_number']) : null;
                if ($invoiceNumber !== null) {
                    $duplicate = Invoice::query()
                        ->where('invoice_number', $invoiceNumber)
                        ->whereKeyNot($invoice->getKey())
                        ->exists();
                    if ($duplicate) {
                        Notification::make()
                            ->title('Invoice number already exists')
                            ->body('Choose a different invoice number.')
                            ->danger()
                            ->send();

                        return;
                    }
                }

                $financeType = isset($data['finance_type']) && is_string($data['finance_type'])
                    ? $data['finance_type']
                    : null;
                if ($financeType === '') {
                    $financeType = null;
                }

                try {
                    DB::transaction(function () use ($invoice, $data, $invoiceNumber, $wasDraft, $financeType, &$published): void {
                        $invoice->forceFill([
                            'contact_id' => filled($data['contact_id'] ?? null) ? (int) $data['contact_id'] : null,
                            'invoice_number' => $invoiceNumber,
                            'invoice_date' => $data['invoice_date'] ?? $invoice->invoice_date,
                            'sum_without_vat' => round((float) ($data['sum_without_vat'] ?? 0), 2),
                            'vat' => round((float) ($data['vat'] ?? 0), 2),
                            'deductible_vat' => round((float) ($data['deductible_vat'] ?? $data['vat'] ?? 0), 2),
                            'sum_inc_vat' => round((float) ($data['sum_inc_vat'] ?? 0), 2),
                            'currency' => Currency::normalize(
                                isset($data['currency']) && is_string($data['currency']) ? $data['currency'] : null,
                            ),
                            'payment_term' => Invoice::resolvePaymentTerm($data['payment_term'] ?? null),
                            'paid_amount' => round((float) ($data['paid_amount'] ?? 0), 2),
                            'paid' => (bool) ($data['paid'] ?? false),
                            'private_provider' => (bool) ($data['private_provider'] ?? false),
                            'comment' => filled($data['comment'] ?? null) ? trim((string) $data['comment']) : null,
                        ])->save();

                        $invoice->applyFinanceCategory($financeType, propagateToContactSiblings: false);

                        $invoice->refresh();
                        if ($wasDraft && $invoice->isReadyToPublish()) {
                            $invoice->forceFill(['is_draft' => false])->save();
                            $published = true;
                            if ($invoice->contact_id !== null) {
                                Contact::query()->find($invoice->contact_id)?->rememberDefaultCategoryFromInvoice($invoice);
                            }
                        }
                    });
                } catch (UniqueConstraintViolationException) {
                    Notification::make()
                        ->title('Invoice number already exists')
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($published ? 'Invoice confirmed' : 'Invoice saved')
                    ->success()
                    ->send();
            });
    }

    protected function resolveInvoiceForQuickView(mixed $invoiceId): Invoice
    {
        return Invoice::query()->findOrFail((int) $invoiceId);
    }

    public function documentEditUrl(Document $document): string
    {
        return DocumentResource::getUrl('edit', ['record' => $document]);
    }

    public function linkedDocumentUrl(Document $document): ?string
    {
        // Bank Statements document labels open SharePoint only — never internal routes.
        if (filled($document->sharepoint_web_url)
            && ! str_contains((string) parse_url((string) $document->sharepoint_web_url, PHP_URL_HOST), 'localhost')
            && preg_match('#^https://#i', (string) $document->sharepoint_web_url) === 1
        ) {
            return (string) $document->sharepoint_web_url;
        }

        if (is_array($document->sharepoint_files)) {
            foreach ($document->sharepoint_files as $file) {
                $url = is_array($file) ? trim((string) ($file['web_url'] ?? '')) : '';
                if ($url !== '' && preg_match('#^https://#i', $url) === 1) {
                    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
                    if ($host !== '' && ! str_contains($host, 'localhost') && $host !== '127.0.0.1') {
                        return $url;
                    }
                }
            }
        }

        return null;
    }

    public function salaryPaymentUrl(EmployeeMonthlyPayment $payment): ?string
    {
        $payment->loadMissing('payslipDocument');

        return $payment->payslipDocument?->displayFileUrl()
            ?? ($payment->payslip_document_id
                ? DocumentResource::getUrl('edit', ['record' => $payment->payslip_document_id])
                : null);
    }

    public function salaryPaymentLabel(EmployeeMonthlyPayment $payment): string
    {
        return BankStatementSalaryMatcher::pickerLabel($payment);
    }

    public function businessTripUrl(BusinessTripRequest $trip): ?string
    {
        return BusinessTripRequestResource::getUrl('edit', ['record' => $trip]);
    }

    public function businessTripLabel(BusinessTripRequest $trip): string
    {
        return BankStatementBusinessTripMatcher::pickerLabel($trip);
    }

    public function viewBusinessTripPaymentsAction(): Action
    {
        return Action::make('viewBusinessTripPayments')
            ->modalHeading(function (array $arguments): string {
                $trip = $this->resolveBusinessTrip($arguments['tripId'] ?? null);
                $name = $trip->employee?->fullName() ?: 'Business trip';

                return 'Linked bank payments — '.$name;
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalWidth('3xl')
            ->modalContent(function (array $arguments): Htmlable {
                $trip = $this->resolveBusinessTrip($arguments['tripId'] ?? null);
                $trip->loadMissing(['employee', 'bankStatementTransactions']);

                $payments = $trip->bankStatementTransactions
                    ->sortBy([
                        fn (BankStatementTransaction $row) => optional($row->booking_date)?->format('Y-m-d') ?? '',
                        fn (BankStatementTransaction $row) => (int) $row->getKey(),
                    ])
                    ->values();

                $currentId = is_numeric($arguments['transactionId'] ?? null)
                    ? (int) $arguments['transactionId']
                    : null;

                return new HtmlString(view('filament.admin.pages.partials.business-trip-linked-payments', [
                    'trip' => $trip,
                    'payments' => $payments,
                    'currentTransactionId' => $currentId,
                ])->render());
            });
    }

    private function resolveBusinessTrip(mixed $tripId): BusinessTripRequest
    {
        if (! is_numeric($tripId)) {
            throw new \RuntimeException('Business trip not found.');
        }

        return BusinessTripRequest::query()
            ->with(['employee', 'bankStatementTransactions'])
            ->findOrFail((int) $tripId);
    }

    private function resolveTransaction(mixed $transactionId): BankStatementTransaction
    {
        if (! is_numeric($transactionId)) {
            throw new \RuntimeException('Bank statement line not found.');
        }

        return BankStatementTransaction::query()
            ->with('import')
            ->findOrFail((int) $transactionId);
    }

    /**
     * @return Collection<string, Collection<int, BankStatementTransaction>>
     */
    public function getMonthGroups(): Collection
    {
        $cacheKey = md5(json_encode([
            $this->filters,
            $this->rowLimit,
        ], JSON_THROW_ON_ERROR));

        if ($this->monthGroupsCache !== null && $this->monthGroupsCacheKey === $cacheKey) {
            return $this->monthGroupsCache;
        }

        $this->monthGroupsCache = $this->computeMonthGroups();
        $this->monthGroupsCacheKey = $cacheKey;

        return $this->monthGroupsCache;
    }

    private function computeMonthGroups(): Collection
    {
        // Warm request-local IBAN map (party cells + own-transfer checks).
        CompanyBankAccount::ownAccountIdentifierMap();

        $baseQuery = BankStatementTransaction::query()
            ->orderByDesc('booking_date')
            ->orderByDesc('id');
        $this->applyFilters($baseQuery);

        // Lightweight load for totals / filtering — no relation graph.
        $transactions = (clone $baseQuery)->get();

        // Invoice/contract/salary matching scans large candidate sets and routinely
        // exceeds Cloudflare timeouts on production. Only run it when the user opens
        // "Suggested matches" (Scan for links sets that filter).
        $linkStatus = $this->filters['link_status'] ?? $this->filters['invoice_status'] ?? null;
        $shouldSuggest = $linkStatus === 'suggested';

        $invoiceSuggestions = collect();
        $paymentSuggestions = collect();
        $salarySuggestions = collect();
        $tripSuggestions = collect();

        $paymentStatus = $this->filters['payment_status'] ?? null;
        $needsSettlementFilter = in_array($paymentStatus, ['overpaid', 'settled', 'underpaid', 'refund', 'refunded'], true);

        // Settlement / suggestion paths need relations on the candidate set.
        if ($shouldSuggest || $needsSettlementFilter) {
            $transactions = $this->hydrateTransactions($transactions->pluck('id')->all());
        }

        if ($shouldSuggest) {
            $invoiceSuggestions = BankStatementInvoiceMatcher::suggestFor($transactions);
            $remaining = $transactions->reject(
                fn (BankStatementTransaction $row): bool => $invoiceSuggestions->has($row->getKey()),
            )->values();
            $paymentSuggestions = BankStatementPaymentMatcher::suggestFor($remaining);
            $afterContracts = $remaining->reject(
                fn (BankStatementTransaction $row): bool => $paymentSuggestions->has($row->getKey()),
            )->values();
            $salarySuggestions = BankStatementSalaryMatcher::suggestFor($afterContracts);
            $afterSalary = $afterContracts->reject(
                fn (BankStatementTransaction $row): bool => $salarySuggestions->has($row->getKey()),
            )->values();
            $tripSuggestions = BankStatementBusinessTripMatcher::suggestFor($afterSalary);
        }

        if ($shouldSuggest) {
            $transactions = $transactions
                ->filter(fn (BankStatementTransaction $row): bool => ! $row->isResolved()
                    && ($invoiceSuggestions->has($row->getKey())
                        || $paymentSuggestions->has($row->getKey())
                        || $salarySuggestions->has($row->getKey())
                        || $tripSuggestions->has($row->getKey())))
                ->values();
        }

        if ($needsSettlementFilter) {
            $wanted = (string) $paymentStatus;
            $transactions = $transactions
                ->filter(fn (BankStatementTransaction $row): bool => ($row->settlementSummary()['status'] ?? null) === $wanted)
                ->values();
        }

        $this->filteredRowCount = $transactions->count();
        $this->monthSummariesByKey = $transactions
            ->groupBy('month_key')
            ->map(fn (Collection $rows): array => $this->monthSummary($rows))
            ->all();

        $visible = $transactions->take($this->rowLimit)->values();

        // Default browsing: hydrate only the visible page of rows.
        if (! $shouldSuggest && ! $needsSettlementFilter) {
            $visible = $this->hydrateTransactions($visible->pluck('id')->all());
        } else {
            $visibleIds = $visible->pluck('id')->all();
            $visible = $transactions
                ->filter(fn (BankStatementTransaction $row): bool => in_array($row->getKey(), $visibleIds, true))
                ->values();
        }

        $relatedInvoiceIds = [];
        if ($shouldSuggest) {
            foreach ($visible as $transaction) {
                $relatedInvoiceIds = [
                    ...$relatedInvoiceIds,
                    ...BankStatementInvoiceMatcher::batchInvoiceIdsFor($transaction),
                    ...BankStatementInvoiceMatcher::alternativeInvoiceIdsFor($transaction),
                ];
            }
        }
        $relatedInvoices = $shouldSuggest
            ? BankStatementInvoiceMatcher::invoicesByIds($relatedInvoiceIds)
            : collect();

        foreach ($visible as $transaction) {
            $suggestedInvoice = $invoiceSuggestions->get($transaction->getKey());
            if (
                $suggestedInvoice instanceof Invoice
                && $transaction->hasDismissedInvoiceSuggestion((int) $suggestedInvoice->getKey())
            ) {
                $suggestedInvoice = null;
            }

            $batchIds = $shouldSuggest && $suggestedInvoice !== null
                ? array_values(array_filter(
                    BankStatementInvoiceMatcher::batchInvoiceIdsFor($transaction),
                    fn (int $id): bool => ! $transaction->hasDismissedInvoiceSuggestion($id),
                ))
                : [];
            // If the whole batch was dismissed, hide the suggestion UI.
            if ($suggestedInvoice === null) {
                $batchIds = [];
            } elseif (
                $batchIds !== []
                && collect($batchIds)->every(
                    fn (int $id): bool => $transaction->hasDismissedInvoiceSuggestion($id),
                )
            ) {
                $suggestedInvoice = null;
                $batchIds = [];
            }

            $transaction->setRelation('suggestedInvoice', $suggestedInvoice);
            $batch = collect($batchIds)
                ->map(fn (int $id) => $relatedInvoices->get($id))
                ->filter()
                ->values();
            $transaction->setRelation(
                'suggestedInvoiceBatch',
                $batch,
            );
            $transaction->setAttribute(
                'suggested_invoice_is_fifo',
                $shouldSuggest
                    && $suggestedInvoice !== null
                    && BankStatementInvoiceMatcher::isFifoCoverageSuggestion($transaction),
            );
            $altIds = $shouldSuggest
                ? array_values(array_filter(
                    BankStatementInvoiceMatcher::alternativeInvoiceIdsFor($transaction),
                    fn (int $id): bool => ! $transaction->hasDismissedInvoiceSuggestion($id),
                ))
                : [];
            $transaction->setRelation(
                'suggestedInvoiceAlternatives',
                collect($altIds)
                    ->map(fn (int $id) => $relatedInvoices->get($id))
                    ->filter()
                    ->values(),
            );
            $transaction->setRelation(
                'suggestedPayment',
                $paymentSuggestions->get($transaction->getKey()),
            );
            $transaction->setRelation(
                'suggestedSalaryPayment',
                $salarySuggestions->get($transaction->getKey()),
            );
            $transaction->setRelation(
                'suggestedBusinessTrip',
                $tripSuggestions->get($transaction->getKey()),
            );
        }

        return $visible
            ->groupBy('month_key')
            ->sortKeysDesc();
    }

    /**
     * @param  list<int|string>  $ids
     * @return Collection<int, BankStatementTransaction>
     */
    private function hydrateTransactions(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $order = array_flip(array_map('intval', $ids));

        return BankStatementTransaction::query()
            ->with([
                'import',
                'invoice.contact',
                'invoice.incomeType',
                'invoice.expenseType',
                'invoices.contact',
                'invoices.incomeType',
                'invoices.expenseType',
                'payment.contact',
                'employeeMonthlyPayment.employee',
                'employeeMonthlyPayment.payslipDocument',
                'businessTripRequest.employee',
                'businessTripRequest.documents',
                'document.documentType',
            ])
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (BankStatementTransaction $row): int => $order[(int) $row->getKey()] ?? PHP_INT_MAX)
            ->values();
    }

    /**
     * @return array{income: float, outcome: float, net: float, count: int, banks: string}
     */
    public function monthSummaryFor(string $monthKey): array
    {
        return $this->monthSummariesByKey[$monthKey] ?? [
            'income' => 0.0,
            'outcome' => 0.0,
            'net' => 0.0,
            'count' => 0,
            'banks' => '',
        ];
    }

    public function listIsTruncated(): bool
    {
        return $this->filteredRowCount > $this->rowLimit;
    }

    public function loadMoreRows(): void
    {
        $this->rowLimit += 100;
        $this->monthGroupsCache = null;
        $this->monthGroupsCacheKey = null;
    }

    public function updatedFilters(): void
    {
        $this->rowLimit = 100;
        $this->selectedTransactionIds = [];
        $this->monthGroupsCache = null;
        $this->monthGroupsCacheKey = null;
    }

    /**
     * @param  Collection<int, BankStatementTransaction>  $transactions
     * @return array{income: float, outcome: float, net: float, count: int, banks: string}
     */
    public function monthSummary(Collection $transactions): array
    {
        $income = round($transactions->sum(fn (BankStatementTransaction $row): float => $row->incomeAmount()), 2);
        $outcome = round($transactions->sum(fn (BankStatementTransaction $row): float => $row->outcomeAmount()), 2);
        $banks = $transactions
            ->map(fn (BankStatementTransaction $row): string => trim((string) ($row->bank_name ?: $row->account_iban ?: '')))
            ->filter()
            ->unique()
            ->values();

        return [
            'income' => $income,
            'outcome' => $outcome,
            'net' => round($income - $outcome, 2),
            'count' => $transactions->count(),
            'banks' => $banks->implode(', '),
        ];
    }

    public function monthTitle(string $monthKey): string
    {
        try {
            return Carbon::createFromFormat('Y-m', $monthKey)->format('F Y');
        } catch (\Throwable) {
            return $monthKey;
        }
    }

    /**
     * SharePoint links for bank statement files uploaded in this month group.
     *
     * @param  Collection<int, BankStatementTransaction>  $transactions
     * @return list<array{
     *     label: string,
     *     url: string,
     *     uploaded_at: ?string,
     *     opening: ?float,
     *     closing: ?float,
     *     account_iban: ?string,
     *     mismatch: ?string
     * }>
     */
    public function monthSharepointStatements(Collection $transactions): array
    {
        $importIds = $transactions
            ->map(fn (BankStatementTransaction $row): int => (int) ($row->bank_statement_import_id ?? 0))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($importIds === []) {
            return [];
        }

        $imports = BankStatementImport::query()
            ->whereIn('id', $importIds)
            ->with(['document', 'transactions'])
            ->orderBy('id')
            ->get();

        $links = [];
        $seenUrls = [];

        foreach ($imports as $import) {
            $url = $import->primarySharepointUrl();
            if ($url === null) {
                $document = $import->document;
                $documentUrl = $document instanceof Document
                    ? trim((string) ($document->sharepoint_web_url ?: ''))
                    : '';
                if ($documentUrl !== '' && preg_match('#^https://#i', $documentUrl) === 1) {
                    $url = $documentUrl;
                }
            }

            if ($url === null || isset($seenUrls[$url])) {
                continue;
            }

            $seenUrls[$url] = true;
            $check = BankStatementBalanceCheck::forImport($import);
            $links[] = [
                'label' => $import->displayName(),
                'url' => $url,
                'uploaded_at' => $import->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i'),
                'opening' => $check['opening'],
                'closing' => $check['closing'],
                'account_iban' => filled($import->account_iban) ? (string) $import->account_iban : null,
                'mismatch' => $check['mismatch'],
            ];
        }

        $byAccount = [];
        foreach ($links as $index => $link) {
            if ($link['account_iban'] === null) {
                continue;
            }

            $byAccount[$link['account_iban']][] = $index;
        }

        foreach ($byAccount as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }

            $openings = [];
            $closings = [];
            foreach ($indexes as $index) {
                $openings[] = $links[$index]['opening'];
                $closings[] = $links[$index]['closing'];
            }

            if (! BankStatementBalanceCheck::amountsDisagree($openings) && ! BankStatementBalanceCheck::amountsDisagree($closings)) {
                continue;
            }

            foreach ($indexes as $index) {
                if ($links[$index]['mismatch'] !== null) {
                    continue;
                }

                $links[$index]['mismatch'] = 'Uploaded statements for this account do not share the same opening or closing balance.';
            }
        }

        return $links;
    }

    public function formatMoney(float $amount): string
    {
        return Money::format($amount);
    }

    public function refreshList(): void
    {
        // Re-render with current filters (Livewire round-trip reloads query results).
    }

    /**
     * @return list<array{filename: string, started_at: string}>
     */
    public function pendingPdfImports(): array
    {
        return PendingBankStatementImports::all(auth()->id());
    }

    public function pollPendingPdfImports(): void
    {
        $hasPending = $this->pendingPdfImports() !== [];

        if ($this->watchingPendingPdfImports && ! $hasPending) {
            $this->watchingPendingPdfImports = false;
            Notification::make()
                ->title('PDF import finished')
                ->body('New lines should appear below. Open the bell if you need the full import summary.')
                ->success()
                ->send();

            return;
        }

        if ($hasPending) {
            $this->watchingPendingPdfImports = true;
        }
    }

    public function resetFilters(): void
    {
        $filters = ['month' => 'last'];

        $this->rowLimit = 100;
        $this->selectedTransactionIds = [];
        $this->filters = $filters;
        $this->filtersForm->fill($filters);
    }

    public function hasActiveFilters(): bool
    {
        $filters = $this->filters ?? [];

        return filled($filters['bank_account'] ?? null)
            || filled($filters['direction'] ?? null)
            || filled($filters['link_status'] ?? null)
            || filled($filters['invoice_status'] ?? null)
            || filled($filters['payment_status'] ?? null)
            || filled($filters['counterpart'] ?? null)
            || filled($filters['description'] ?? null)
            || filled($filters['comment'] ?? null)
            || filled($filters['month'] ?? null);
    }

    /**
     * @return array<string, string>
     */
    private function monthFilterOptions(): array
    {
        $thisKey = now()->format('Y-m');
        $lastKey = now()->subMonthNoOverflow()->format('Y-m');

        $options = [
            'any' => 'All months',
            'this' => 'This month',
            'last' => 'Last month',
        ];

        foreach ($this->availableMonthKeys() as $key) {
            $key = (string) $key;
            if ($key === $thisKey || $key === $lastKey) {
                continue;
            }
            $options[$key] = $this->monthTitle($key);
        }

        return $options;
    }

    public function defaultMonthKey(): string
    {
        return now()->subMonthNoOverflow()->format('Y-m');
    }

    /**
     * @return list<string>
     */
    private function availableMonthKeys(): array
    {
        return BankStatementTransaction::query()
            ->whereNotNull('month_key')
            ->where('month_key', '!=', '')
            ->distinct()
            ->orderByDesc('month_key')
            ->pluck('month_key')
            ->filter(fn ($key): bool => is_string($key) && preg_match('/^\d{4}-\d{2}$/', $key) === 1)
            ->values()
            ->all();
    }

    private function selectedMonthKey(): ?string
    {
        $month = trim((string) ($this->filters['month'] ?? ''));

        if ($month === 'any') {
            return null;
        }

        if ($month === 'this') {
            return now()->format('Y-m');
        }

        if ($month === 'last') {
            return $this->defaultMonthKey();
        }

        $available = $this->availableMonthKeys();

        if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            if ($available === [] || in_array($month, $available, true)) {
                return $month;
            }
        }

        // Soft default: last month while month is empty and no other filters are set.
        if ($this->filtersWidenBeyondMonth()) {
            return null;
        }

        return $this->defaultMonthKey();
    }

    private function filtersWidenBeyondMonth(): bool
    {
        $filters = $this->filters ?? [];

        foreach (['counterpart', 'description', 'bank_account', 'direction', 'link_status', 'invoice_status', 'payment_status', 'comment'] as $key) {
            if (trim((string) ($filters[$key] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    public function isUsingSoftMonthDefault(): bool
    {
        return blank($this->filters['month'] ?? null) && ! $this->filtersWidenBeyondMonth();
    }

    /**
     * @param  Builder<BankStatementTransaction>  $query
     */
    private function applyFilters(Builder $query): void
    {
        $filters = $this->filters ?? [];

        $monthKey = $this->selectedMonthKey();
        if ($monthKey !== null) {
            $query->where('month_key', $monthKey);
        }

        if (filled($filters['bank_account'] ?? null)) {
            $selected = (string) $filters['bank_account'];
            $companyAccount = CompanyBankAccount::resolveFromStatementAccount($selected);
            $identifiers = $companyAccount?->allIdentifiers() ?? [$selected];
            $query->whereIn('account_iban', $identifiers);
        }

        $direction = $filters['direction'] ?? null;
        if ($direction === 'own') {
            $query->ownTransfer();
        } elseif ($direction === 'foreign') {
            // Statement account is not one of the active My Company IBANs / aliases.
            $own = array_keys(CompanyBankAccount::ownAccountIdentifierMap());
            if ($own === []) {
                $query->whereNotNull('account_iban')->where('account_iban', '!=', '');
            } else {
                $query
                    ->whereNotNull('account_iban')
                    ->where('account_iban', '!=', '')
                    ->whereNotIn('account_iban', $own);
            }
        } elseif (filled($direction) && BankStatementDirection::tryFrom((string) $direction) !== null) {
            $query
                ->where('direction', (string) $direction)
                ->notOwnTransfer();
        }

        $linkStatus = $filters['link_status'] ?? $filters['invoice_status'] ?? null;

        if ($linkStatus === 'linked') {
            $query->where(function (Builder $builder): void {
                $builder
                    ->whereNotNull('invoice_id')
                    ->orWhereNotNull('payment_id')
                    ->orWhereNotNull('employee_monthly_payment_id')
                    ->orWhere(function (Builder $statement): void {
                        $statement
                            ->withoutLinkedDocument()
                            ->where(function (Builder $documented): void {
                                $documented->where('no_document_needed', true)
                                    ->orWhere('is_historical', true);

                                foreach (array_merge(
                                    BankStatementDirectionResolver::ownTransferLikePatterns(),
                                    BankStatementDirectionResolver::bankServiceFeeLikePatterns(),
                                ) as $pattern) {
                                    $documented
                                        ->orWhere('description', 'like', $pattern)
                                        ->orWhere('counterpart_name', 'like', $pattern);
                                }
                            })
                            ->whereHas('import', function (Builder $import): void {
                                $import->where(function (Builder $sharepoint): void {
                                    $sharepoint
                                        ->whereNotNull('sharepoint_web_url')
                                        ->where('sharepoint_web_url', '!=', '');
                                });
                            });
                    });
            });
        } elseif ($linkStatus === 'suggested') {
            $query
                ->withoutLinkedDocument()
                ->where('no_document_needed', false)
                ->where('is_historical', false);
        } elseif ($linkStatus === 'historical') {
            $query
                ->withoutLinkedDocument()
                ->where('is_historical', true);
        } elseif ($linkStatus === 'no_document') {
            $query
                ->withoutLinkedDocument()
                ->where(function (Builder $builder): void {
                    $builder
                        ->where('no_document_needed', true)
                        ->orWhere('is_historical', true);

                    foreach (array_merge(
                        BankStatementDirectionResolver::ownTransferLikePatterns(),
                        BankStatementDirectionResolver::bankServiceFeeLikePatterns(),
                    ) as $pattern) {
                        $builder
                            ->orWhere('description', 'like', $pattern)
                            ->orWhere('counterpart_name', 'like', $pattern);
                    }
                });
        } elseif ($linkStatus === 'missing') {
            $query
                ->withoutLinkedDocument()
                ->where('no_document_needed', false)
                ->where('is_historical', false)
                ->where(function (Builder $builder): void {
                    $builder
                        ->whereNull('description')
                        ->orWhere(function (Builder $inner): void {
                            foreach (array_merge(
                                BankStatementDirectionResolver::ownTransferLikePatterns(),
                                BankStatementDirectionResolver::bankServiceFeeLikePatterns(),
                            ) as $pattern) {
                                $inner
                                    ->where('description', 'not like', $pattern)
                                    ->where('counterpart_name', 'not like', $pattern);
                            }
                        });
                });
        }

        $paymentStatus = $filters['payment_status'] ?? null;
        if ($paymentStatus === 'paid') {
            $query->where(function (Builder $builder): void {
                $builder
                    // Outgoing sums are paid by definition (money already left the account).
                    ->where('direction', BankStatementDirection::Debit->value)
                    ->orWhere(function (Builder $incomePaid): void {
                        $incomePaid
                            ->where(function (Builder $unlinked): void {
                                $unlinked->whereNull('invoice_id')->whereNull('payment_id');
                            })
                            ->orWhereHas('invoice', fn (Builder $invoiceQuery): Builder => $this->scopeFullyPaidInvoices($invoiceQuery))
                            ->orWhereHas('payment', fn (Builder $paymentQuery): Builder => $paymentQuery->where('paid', true));
                    });
            });
        } elseif ($paymentStatus === 'partly_paid') {
            $query
                ->where('direction', BankStatementDirection::Credit->value)
                ->whereHas('invoice', fn (Builder $invoiceQuery): Builder => $this->scopePartlyPaidInvoices($invoiceQuery));
        } elseif ($paymentStatus === 'settled') {
            $query
                ->where('overpayment_refunded', true)
                ->where(function (Builder $builder): void {
                    $builder
                        ->whereNotNull('invoice_id')
                        ->orWhereHas('invoices');
                });
        } elseif ($paymentStatus === 'overpaid' || $paymentStatus === 'underpaid') {
            // Computed in getMonthGroups() from bank amount vs linked invoice coverage.
            $query->where(function (Builder $builder): void {
                $builder
                    ->whereNotNull('invoice_id')
                    ->orWhereHas('invoices');
            });
        } elseif ($paymentStatus === 'refund' || $paymentStatus === 'refunded') {
            $direction = $paymentStatus === 'refund'
                ? BankStatementDirection::Debit
                : BankStatementDirection::Credit;

            $query
                ->where('direction', $direction->value)
                ->where(function (Builder $builder): void {
                    foreach (['%refund%', '%grąžinim%', '%grazinim%'] as $pattern) {
                        $builder
                            ->orWhere('description', 'like', $pattern)
                            ->orWhere('counterpart_name', 'like', $pattern)
                            ->orWhere('comment', 'like', $pattern);
                    }
                });
        } elseif ($paymentStatus === 'unpaid') {
            $query
                ->where('direction', BankStatementDirection::Credit->value)
                ->where(function (Builder $builder): void {
                    $builder
                        ->whereHas('invoice', fn (Builder $invoiceQuery): Builder => $this->scopeUnpaidInvoices($invoiceQuery))
                        ->orWhereHas('payment', fn (Builder $paymentQuery): Builder => $paymentQuery->where(function (Builder $payment): void {
                            $payment->where('paid', false)->orWhereNull('paid');
                        }));
                });
        }

        if (filled($filters['counterpart'] ?? null)) {
            $query->where('counterpart_name', (string) $filters['counterpart']);
        }

        $description = trim((string) ($filters['description'] ?? ''));
        if ($description !== '') {
            $query->where('description', 'like', '%'.$description.'%');
        }

        $commentFilter = $filters['comment'] ?? null;
        if ($commentFilter === 'with') {
            $query->whereNotNull('comment')->where('comment', '!=', '');
        } elseif ($commentFilter === 'without') {
            $query->where(function (Builder $builder): void {
                $builder
                    ->whereNull('comment')
                    ->orWhere('comment', '');
            });
        }
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private function scopeFullyPaidInvoices(Builder $query): Builder
    {
        return $query->where(function (Builder $builder): void {
            $builder
                ->where('paid', true)
                ->orWhereRaw('ABS(COALESCE(paid_amount, 0) - sum_inc_vat) < 0.005 AND sum_inc_vat > 0');
        });
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private function scopePartlyPaidInvoices(Builder $query): Builder
    {
        return $query
            ->whereRaw('COALESCE(paid_amount, 0) > 0.004')
            ->where(function (Builder $builder): void {
                $builder
                    ->where('paid', false)
                    ->orWhereNull('paid');
            })
            ->whereRaw('ABS(COALESCE(paid_amount, 0) - sum_inc_vat) >= 0.005');
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private function scopeUnpaidInvoices(Builder $query): Builder
    {
        return $query
            ->where(function (Builder $builder): void {
                $builder
                    ->where('paid', false)
                    ->orWhereNull('paid');
            })
            ->whereRaw('COALESCE(paid_amount, 0) <= 0.004');
    }

    /**
     * @return array<string, string>
     */
    private function bankAccountOptions(?string $search = null): array
    {
        $query = BankStatementTransaction::query()
            ->whereNotNull('account_iban')
            ->where('account_iban', '!=', '');

        $monthKey = $this->selectedMonthKey();
        if ($monthKey !== null) {
            $query->where('month_key', $monthKey);
        }

        $search = trim((string) $search);
        if ($search !== '') {
            $query->where(function (Builder $builder) use ($search): void {
                $builder
                    ->where('account_iban', 'like', '%'.$search.'%')
                    ->orWhere('bank_name', 'like', '%'.$search.'%');
            });
        }

        return $query
            ->selectRaw('account_iban, MAX(bank_name) as bank_name')
            ->groupBy('account_iban')
            ->orderBy('account_iban')
            ->limit(80)
            ->get()
            ->mapWithKeys(function (BankStatementTransaction $row): array {
                $iban = (string) $row->account_iban;
                $companyAccount = CompanyBankAccount::resolveFromStatementAccount($iban);
                if ($companyAccount !== null) {
                    return [$companyAccount->iban => $companyAccount->displayLabel()];
                }

                $bank = trim((string) ($row->bank_name ?? ''));
                $label = $bank !== '' ? $bank.' · '.$iban : $iban;

                return [$iban => $label];
            })
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function counterpartOptions(?string $search = null): array
    {
        $query = BankStatementTransaction::query()
            ->whereNotNull('counterpart_name')
            ->where('counterpart_name', '!=', '')
            ->orderBy('counterpart_name');

        $monthKey = $this->selectedMonthKey();
        if ($monthKey !== null) {
            $query->where('month_key', $monthKey);
        }

        $search = trim((string) $search);
        if ($search !== '') {
            $query->where('counterpart_name', 'like', '%'.$search.'%');
        }

        return $query
            ->select('counterpart_name')
            ->distinct()
            ->limit(80)
            ->pluck('counterpart_name', 'counterpart_name')
            ->all();
    }

    /**
     * Lines that still need an invoice/contract (same rules as Link = Needs document).
     * Other active filters (account, direction, counterpart, description) are still applied.
     *
     * @return Collection<int, BankStatementTransaction>
     */
    private function missingDocumentTransactions(): Collection
    {
        $previous = $this->filters;
        $filters = is_array($previous) ? $previous : [];
        $filters['link_status'] = 'missing';
        $this->filters = $filters;

        try {
            $query = BankStatementTransaction::query()->with('import');
            $this->applyFilters($query);

            return $query
                ->orderBy('booking_date')
                ->orderBy('id')
                ->get();
        } finally {
            $this->filters = $previous;
        }
    }

    private function exportMissingDocumentsExcel(): StreamedResponse
    {
        $transactions = $this->missingDocumentTransactions();
        $fileName = 'bank-statements-missing-'.now()->format('Ymd-His').'.xls';

        ActivityLogger::logReportDownloaded('Bank statements missing documents XLS', 'xls', properties: [
            'file_name' => $fileName,
            'count' => $transactions->count(),
        ]);

        return response()->streamDownload(function () use ($transactions): void {
            echo '<table border="1"><tr>';
            foreach ([
                'Payment date',
                'From',
                'To',
                'Description',
                'Direction',
                'Income',
                'Outcome',
            ] as $header) {
                echo '<th>'.e($header).'</th>';
            }
            echo '</tr>';

            $incomeTotal = 0.0;
            $outcomeTotal = 0.0;

            foreach ($transactions as $transaction) {
                $isIncome = (bool) $transaction->direction?->isIncome();
                $amount = (float) $transaction->amount;
                if ($isIncome) {
                    $incomeTotal += $amount;
                } else {
                    $outcomeTotal += $amount;
                }

                echo '<tr>';
                echo '<td>'.e($transaction->booking_date?->format('Y-m-d') ?? '').'</td>';
                echo '<td>'.e($transaction->partyLine($transaction->fromParty())).'</td>';
                echo '<td>'.e($transaction->partyLine($transaction->toParty())).'</td>';
                echo '<td>'.e((string) ($transaction->description ?? '')).'</td>';
                echo '<td>'.e($transaction->direction?->label() ?? '').'</td>';
                echo '<td>'.e($isIncome ? number_format($amount, 2, '.', '') : '').'</td>';
                echo '<td>'.e(! $isIncome ? number_format($amount, 2, '.', '') : '').'</td>';
                echo '</tr>';
            }

            echo '<tr>';
            echo '<th colspan="5">Total</th>';
            echo '<th>'.e(number_format($incomeTotal, 2, '.', '')).'</th>';
            echo '<th>'.e(number_format($outcomeTotal, 2, '.', '')).'</th>';
            echo '</tr></table>';
        }, $fileName, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
        ]);
    }
}
