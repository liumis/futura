<?php

namespace App\Filament\Admin\Pages;

use App\Enums\InvoiceLanguage;
use App\Filament\Admin\Concerns\ManagesInvoiceUploads;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Jobs\ImportInvoiceUploadJob;
use App\Models\BankStatementTransaction;
use App\Models\Contact;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceCode;
use App\Models\InvoiceFinanceLine;
use App\Models\Order;
use App\Models\OriginCountry;
use App\Models\Product;
use App\Models\Project;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Models\VatRate;
use App\Services\ActivityLogger;
use App\Services\BankStatements\BankStatementInvoiceMatcher;
use App\Services\InvoiceDefaultFinanceLines;
use App\Services\InvoiceMailer;
use App\Services\InvoicePdfGenerator;
use App\Services\InvoiceSepaExporter;
use App\Services\OpenInvoicesReportBuilder;
use App\Services\OrderInvoiceCreator;
use App\Services\VatRateResolver;
use App\Support\Money;
use App\Support\ReportDateRange;
use App\Support\UploadLimits;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DbSchema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use UnitEnum;

class Invoices extends Page implements HasForms
{
    use InteractsWithForms;
    use ManagesInvoiceUploads;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Invoices';

    protected static string|UnitEnum|null $navigationGroup = 'Finances';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.admin.pages.invoices';

    /**
     * @var array<string, mixed> | null
     */
    #[Url(as: 'filters', history: true)]
    public ?array $filters = [];

    /**
     * @var array<string, mixed>|null
     */
    public ?array $bulkUpload = [];

    public ?string $bulkImportFlash = null;

    /**
     * @var list<string>
     */
    public array $selectedInvoiceIds = [];

    /**
     * Partial SEPA amounts keyed by invoice id string.
     *
     * @var array<string, float|string|null>
     */
    public array $paymentAmounts = [];

    public bool $selectAllInvoices = false;

    #[Url(as: 'sort', history: true)]
    public string $sortColumn = 'upload_date';

    #[Url(as: 'dir', history: true)]
    public string $sortDirection = 'desc';

    /**
     * Cap hydrated rows (especially All months) so Cloudflare cannot 504.
     */
    public int $rowLimit = 150;

    public int $filteredRowCount = 0;

    /**
     * When true, the next getInvoices() run attaches bank-payment suggestions
     * (expensive — only for Scan / suggested filter).
     */
    public bool $includePaymentSuggestions = false;

    /**
     * Request-local cache so Scan payments + the blade render do not run matching twice.
     */
    private ?Collection $invoicesListCache = null;

    private ?string $invoicesListCacheKey = null;

    public function mount(): void
    {
        // Keep Livewire #[Url] filters; only fill gaps / apply deep-link overrides.
        $filters = is_array($this->filters) ? $this->filters : [];

        $contactId = request()->query('contact_id')
            ?? data_get($filters, 'contact_id');

        if (filled($contactId) && is_numeric($contactId)) {
            $filters['contact_id'] = (int) $contactId;
        }

        $editInvoiceId = request()->query('edit_invoice');
        if (is_numeric($editInvoiceId)) {
            $filters['month'] = 'any';
            $invoiceNumber = Invoice::query()->whereKey((int) $editInvoiceId)->value('invoice_number');
            $filters['invoice_number'] = filled($invoiceNumber)
                ? (string) $invoiceNumber
                : (string) $editInvoiceId;
        }

        if (! array_key_exists('month', $filters) || blank($filters['month'] ?? null)) {
            // Deep-links with contact/invoice search look across all months; otherwise
            // the most recent month that actually has invoices (not an empty "last month").
            $filters['month'] = (isset($filters['contact_id']) || filled($filters['invoice_number'] ?? null))
                ? 'any'
                : ($this->invoiceMonthKeysWithData()[0] ?? 'any');
        }

        $this->filters = $filters;
        $this->filtersForm->fill($filters);
        $this->bulkUploadForm->fill([]);

        if (is_numeric($editInvoiceId)) {
            $this->mountAction('invoiceDetails', ['invoiceId' => (int) $editInvoiceId]);
        }
    }

    /**
     * @return array<int, string>
     */
    protected function getForms(): array
    {
        return [
            'filtersForm',
            'bulkUploadForm',
        ];
    }

    public function bulkUploadForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('bulkUpload')
            ->components([
                FileUpload::make('paths')
                    ->label('1. Choose files')
                    ->helperText(UploadLimits::withExistingNote('PDF, JPG, or PNG — multiple OK. Green “Upload complete” only means the file is staged here. Nothing is imported until you click Process below. OCR/AI then creates a draft for each file (bell notification).'))
                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                    ->maxSize(UploadLimits::MAX_KILOBYTES)
                    ->multiple()
                    ->disk('public')
                    ->directory('invoices/bulk')
                    ->visibility('public')
                    ->required()
                    ->live()
                    ->columnSpanFull()
                    ->extraAttributes([
                        'class' => 'invoice-fancy-upload',
                    ]),
            ]);
    }

    public function bulkUploadFileCount(): int
    {
        $paths = $this->bulkUpload['paths'] ?? null;

        if ($paths === null || $paths === '' || $paths === []) {
            return 0;
        }

        if (! is_array($paths)) {
            return filled($paths) ? 1 : 0;
        }

        // FilePond / Livewire may hold TemporaryUploadedFile objects, not only strings.
        return count(array_filter($paths, static fn ($path): bool => filled($path)));
    }

    public function importBulkUploads(): void
    {
        $this->bulkImportFlash = null;

        $state = $this->bulkUploadForm->getState();
        $paths = $state['paths'] ?? [];
        if (is_string($paths)) {
            $paths = [$paths];
        }

        if (! is_array($paths) || $paths === []) {
            Notification::make()
                ->title('No files selected')
                ->body('Drop or browse files first, then click Process.')
                ->warning()
                ->send();
            $this->dispatch('bulk-import-finished');

            return;
        }

        if (! SharepointSetting::instance()->isReady()) {
            Notification::make()
                ->title('SharePoint is not configured')
                ->body('Enable SharePoint under System → Integrations → SharePoint. Invoice files are stored only on SharePoint.')
                ->danger()
                ->send();
            $this->dispatch('bulk-import-finished');

            return;
        }

        $queued = 0;
        $missing = 0;
        $userId = auth()->id();

        foreach ($paths as $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }

            if (! Storage::disk('public')->exists($path)) {
                $missing++;

                continue;
            }

            ImportInvoiceUploadJob::dispatch(
                $path,
                basename($path),
                $userId !== null ? (int) $userId : null,
                'public',
            )->afterResponse();
            $queued++;
        }

        $this->bulkUploadForm->fill([]);
        $this->bulkUpload = [];

        if ($queued === 0) {
            Notification::make()
                ->title('No files could be queued')
                ->body($missing > 0 ? 'Uploaded files were not found on the server — try again.' : null)
                ->danger()
                ->send();
            $this->dispatch('bulk-import-finished');

            return;
        }

        $this->bulkImportFlash = $queued === 1
            ? 'Import started for 1 file — OCR/AI is running in the background. Use Review drafts below when rows appear (bell also notifies per file).'
            : "Import started for {$queued} files — OCR/AI is running in the background. Use Review drafts below when rows appear (bell also notifies per file).";

        Notification::make()
            ->title($queued === 1 ? 'Import started' : "{$queued} imports started")
            ->body('OCR/AI runs in the background. Check the bell for each file, or open Review drafts on this page.')
            ->success()
            ->seconds(8)
            ->send();

        // Uploads always land as drafts — jump the list to the review queue.
        $this->showReviewQueue(scroll: true);
        $this->dispatch('bulk-import-finished');
    }

    /**
     * Focus the post-OCR review queue: Needs review + All months, newest uploads first.
     */
    public function showReviewQueue(bool $scroll = true): void
    {
        $filters = array_merge($this->filters ?? [], [
            'month' => 'any',
            'draft_status' => 'draft',
        ]);

        $this->filters = $filters;
        $this->filtersForm->fill($filters);
        $this->sortColumn = 'upload_date';
        $this->sortDirection = 'desc';
        $this->includePaymentSuggestions = false;

        if ($scroll) {
            $this->dispatch('scroll-to-review-queue');
        }
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('scanAndMarkPaid')
                ->label('Scan & mark paid')
                ->icon('heroicon-o-check-badge')
                ->color('primary')
                ->tooltip('Find confident bank-statement matches for unpaid invoices and mark them paid')
                ->requiresConfirmation()
                ->modalHeading('Scan bank statements and mark paid?')
                ->modalDescription('Links only confident one-to-one bank matches for unpaid invoices in the current filters, then marks them paid. Ambiguous matches are left unpaid.')
                ->modalSubmitActionLabel('Scan & mark paid')
                ->action(fn () => $this->scanAndMarkPaid()),

            Action::make('scanSuggestedPayments')
                ->label('Scan for review')
                ->icon('heroicon-o-magnifying-glass-circle')
                ->color('gray')
                ->tooltip('Find suggested bank matches without marking — review each row, then Confirm suggested')
                ->action(fn () => $this->scanSuggestedPayments()),

            Action::make('confirmAllSuggestedPayments')
                ->label('Confirm all suggested')
                ->icon('heroicon-o-link')
                ->color('gray')
                ->tooltip('Link every currently suggested bank payment for the filtered invoices')
                ->requiresConfirmation()
                ->modalHeading('Confirm all suggested payments')
                ->modalDescription('This will link every invoice that currently has a suggested bank payment (respecting active filters).')
                ->modalSubmitActionLabel('Confirm all')
                ->action(fn () => $this->confirmAllSuggestedPayments()),

            Action::make('issueInvoice')
                ->label('Issue invoice')
                ->icon('heroicon-o-document-plus')
                ->color('primary')
                ->tooltip('Create an outgoing invoice (e.g. services) with the next FTE number and generate PDF')
                ->url(IssueInvoice::getUrl()),
            Action::make('newInvoice')
                ->label('Upload invoice')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->tooltip('Upload a supplier / incoming invoice PDF')
                ->url(NewInvoice::getUrl()),
            $this->fillMissingCategoriesFromSuppliersAction(),
            $this->prefillLedgerAction(),
            // Selection-dependent actions render above the table so Livewire remorphs
            // disabled/label state with the checkbox selection (page header can stay stale).
        ];
    }

    /**
     * @return list<Action>
     */
    public function selectionToolbarActions(): array
    {
        return array_map(
            fn (Action $action): Action => $this->cacheAction($action),
            [
                $this->makeBankPaymentAction(),
                $this->exportSelectedExcelAction(),
                $this->massMarkAsPaidAction(),
                $this->massSendEmailAction(),
                $this->massChangeCategoryAction(),
            ],
        );
    }

    public function exportSelectedExcelAction(): Action
    {
        return Action::make('exportSelectedExcel')
            ->label(fn (): string => $this->selectedInvoiceCount() > 0
                ? 'Export to Excel ('.$this->selectedInvoiceCount().')'
                : 'Export to Excel')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->disabled(fn (): bool => $this->selectedInvoiceCount() < 1)
            ->action(fn (): mixed => $this->exportSelectedExcel());
    }

    public function makeBankPaymentAction(): Action
    {
        return Action::make('makeBankPayment')
            ->label(fn (): string => $this->selectedInvoiceCount() > 0
                ? 'Generate SEPA ('.$this->selectedInvoiceCount().')'
                : 'Generate SEPA')
            ->icon('heroicon-o-banknotes')
            ->color('primary')
            ->disabled(fn (): bool => $this->selectedInvoiceCount() < 1)
            ->modalHeading(fn (): string => 'Generate SEPA payment')
            ->modalDescription('Amounts default to the remaining balance. Change an amount for a partial payment, then download the bank file.')
            ->modalSubmitActionLabel('Download SEPA XML')
            ->modalWidth('4xl')
            ->fillForm(fn (): array => [
                'payments' => $this->sepaPaymentFormRows(),
            ])
            ->schema([
                Repeater::make('payments')
                    ->label('Invoices to pay')
                    ->helperText('Remove a row to skip that invoice. Amount cannot exceed the remaining balance.')
                    ->table([
                        TableColumn::make('Invoice'),
                        TableColumn::make('Company'),
                        TableColumn::make('Remaining')
                            ->alignment(Alignment::End)
                            ->width('8rem'),
                        TableColumn::make('Pay now')
                            ->alignment(Alignment::End)
                            ->width('9rem'),
                    ])
                    ->schema([
                        Hidden::make('invoice_id'),

                        TextInput::make('invoice_number')
                            ->label('Invoice')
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

    public function massMarkAsPaidAction(): Action
    {
        return Action::make('massMarkAsPaid')
            ->label(fn (): string => $this->selectedInvoiceCount() > 0
                ? 'Mark as paid ('.$this->selectedInvoiceCount().')'
                : 'Mark as paid')
            ->icon('heroicon-o-check-circle')
            ->color('gray')
            ->disabled(fn (): bool => $this->selectedInvoiceCount() < 1)
            ->requiresConfirmation()
            ->modalHeading(fn (): string => 'Mark '.$this->selectedInvoiceCount().' invoice(s) as paid')
            ->modalDescription('Paid amount will be set to each invoice total.')
            ->modalSubmitActionLabel('Mark as paid')
            ->action(function (): void {
                $invoices = $this->selectedInvoices();
                if ($invoices->isEmpty()) {
                    Notification::make()
                        ->title('No invoice selected')
                        ->warning()
                        ->send();

                    return;
                }

                $updated = 0;
                foreach ($invoices as $invoice) {
                    if ($invoice->isFullyPaid()) {
                        continue;
                    }

                    $invoice->markFullyPaid();
                    $updated++;
                }

                if ($updated === 0) {
                    Notification::make()
                        ->title('Already paid')
                        ->body('All selected invoices are already marked as paid.')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Marked as paid')
                    ->body($updated.' invoice(s) updated.')
                    ->success()
                    ->send();
            });
    }

    public function massSendEmailAction(): Action
    {
        return Action::make('massSendEmail')
            ->label(fn (): string => $this->selectedInvoiceCount() > 0
                ? 'Send email ('.$this->selectedInvoiceCount().')'
                : 'Send email')
            ->icon('heroicon-o-paper-airplane')
            ->color('gray')
            ->disabled(fn (): bool => $this->selectedInvoiceCount() < 1)
            ->modalHeading(fn (): string => 'Send email to '.$this->selectedInvoiceCount().' invoice(s)')
            ->modalDescription('Each invoice is sent to its own default recipient (order customer or contact email), unless you override the address below. Use {number} in subject/body for the invoice number.')
            ->modalSubmitActionLabel('Send emails')
            ->schema([
                TextInput::make('email')
                    ->label('Override email (optional)')
                    ->email()
                    ->maxLength(255)
                    ->helperText('Leave empty to use each invoice’s default recipient.'),

                TextInput::make('subject')
                    ->label('Subject')
                    ->required()
                    ->maxLength(255)
                    ->default('Invoice {number}'),

                Select::make('invoice_language')
                    ->label('Invoice language')
                    ->options(InvoiceLanguage::options())
                    ->default(InvoiceLanguage::Lithuanian->value)
                    ->native(false)
                    ->required(),

                Textarea::make('body')
                    ->label('Text')
                    ->rows(10)
                    ->required()
                    ->default("Hello,\n\nPlease find your invoice {number}.\n\nThank you for your business.")
                    ->columnSpanFull(),

                Checkbox::make('attach_invoice')
                    ->label('Attach invoice')
                    ->default(true),
            ])
            ->action(function (array $data): void {
                $invoices = $this->selectedInvoices(['order.user', 'contact']);
                if ($invoices->isEmpty()) {
                    Notification::make()
                        ->title('No invoice selected')
                        ->warning()
                        ->send();

                    return;
                }

                $overrideEmail = trim((string) ($data['email'] ?? ''));
                $subjectTemplate = (string) ($data['subject'] ?? '');
                $bodyTemplate = (string) ($data['body'] ?? '');
                $attach = (bool) ($data['attach_invoice'] ?? false);
                $language = InvoiceLanguage::normalize($data['invoice_language'] ?? null);

                $sent = 0;
                $skipped = [];
                $failed = [];

                foreach ($invoices as $invoice) {
                    $email = $overrideEmail !== ''
                        ? $overrideEmail
                        : (InvoiceMailer::defaultRecipientEmail($invoice) ?? '');

                    if ($email === '') {
                        $skipped[] = $invoice->displayNumber();

                        continue;
                    }

                    $number = filled($invoice->invoice_number)
                        ? (string) $invoice->invoice_number
                        : '#'.$invoice->getKey();

                    try {
                        InvoiceMailer::send(
                            $invoice,
                            $email,
                            str_replace('{number}', $number, $subjectTemplate),
                            str_replace('{number}', $number, $bodyTemplate),
                            $attach,
                            $language,
                        );
                        $sent++;
                    } catch (Throwable $exception) {
                        $failed[] = $invoice->displayNumber().': '.$exception->getMessage();
                    }
                }

                if ($sent > 0) {
                    Notification::make()
                        ->title($sent.' email(s) sent')
                        ->body(trim(
                            ($skipped !== [] ? 'Skipped (no email): '.implode(', ', $skipped).'. ' : '')
                            .($failed !== [] ? 'Failed: '.implode(' · ', array_slice($failed, 0, 5)) : '')
                        ) ?: null)
                        ->success()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('No emails were sent')
                    ->body(trim(
                        ($skipped !== [] ? 'Missing recipient: '.implode(', ', $skipped).'. ' : '')
                        .($failed !== [] ? implode(' · ', array_slice($failed, 0, 5)) : '')
                    ) ?: 'Check recipients and try again.')
                    ->warning()
                    ->send();
            });
    }

    public function massChangeCategoryAction(): Action
    {
        return Action::make('massChangeCategory')
            ->label(fn (): string => $this->selectedInvoiceCount() > 0
                ? 'Set category ('.$this->selectedInvoiceCount().')'
                : 'Set category')
            ->icon('heroicon-o-tag')
            ->color('gray')
            ->disabled(fn (): bool => $this->selectedInvoiceCount() < 1)
            ->modalHeading(fn (): string => 'Set category for '.$this->selectedInvoiceCount().' invoice(s)')
            ->modalSubmitActionLabel('Apply')
            ->schema([
                Select::make('finance_type')
                    ->label('Category')
                    ->options(fn (): array => Invoice::financeCategorySelectOptions())
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->helperText('Leave empty to clear the category (Missing category).'),
            ])
            ->action(function (array $data): void {
                $invoices = $this->selectedInvoices();
                if ($invoices->isEmpty()) {
                    Notification::make()
                        ->title('No invoice selected')
                        ->warning()
                        ->send();

                    return;
                }

                $value = isset($data['finance_type']) && is_string($data['finance_type'])
                    ? $data['finance_type']
                    : null;
                if ($value === '') {
                    $value = null;
                }

                foreach ($invoices as $invoice) {
                    // Mass apply only selected rows; sibling fill is the dedicated action.
                    $invoice->applyFinanceCategory($value, propagateToContactSiblings: false);
                }

                Notification::make()
                    ->title('Category updated')
                    ->body($invoices->count().' invoice(s) updated.')
                    ->success()
                    ->send();
            });
    }

    public function fillMissingCategoriesFromSuppliersAction(): Action
    {
        return Action::make('fillMissingCategoriesFromSuppliers')
            ->label('Fill missing from suppliers')
            ->icon('heroicon-o-sparkles')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Fill missing categories from suppliers?')
            ->modalDescription('For each supplier that already has a default category or at least one categorized invoice, apply that category to all their uncategorized invoices.')
            ->modalSubmitActionLabel('Fill missing')
            ->action(function (): void {
                $result = Invoice::fillMissingCategoriesFromContactHistory();

                if ($result['invoices'] === 0) {
                    Notification::make()
                        ->title('Nothing to fill')
                        ->body('No uncategorized invoices had a supplier default or sibling category.')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Missing categories filled')
                    ->body(sprintf(
                        '%d invoice(s) across %d supplier(s).',
                        $result['invoices'],
                        $result['contacts'],
                    ))
                    ->success()
                    ->send();
            });
    }

    public function prefillLedgerAction(): Action
    {
        return Action::make('prefillLedger')
            ->label('Prefill ledger')
            ->icon('heroicon-o-queue-list')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Prefill missing ledger lines?')
            ->modalDescription('For invoices that already have a category (sales or purchase type) but no ledger lines, generate the default journal. Purchases use the mapped expense account (Transportas, IT, …) plus VAT and suppliers. Existing lines are not changed.')
            ->modalSubmitActionLabel('Prefill')
            ->action(function (): void {
                $result = InvoiceDefaultFinanceLines::applyMissing();

                if ($result['invoices'] === 0) {
                    Notification::make()
                        ->title('Nothing to prefill')
                        ->body('Every categorized invoice already has ledger lines, or still has no category.')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Ledger prefilled')
                    ->body(sprintf(
                        '%d invoice(s) · %d line(s).',
                        $result['invoices'],
                        $result['lines'],
                    ))
                    ->success()
                    ->send();
            });
    }

    /**
     * @param  list<string>  $with
     * @return Collection<int, Invoice>
     */
    private function selectedInvoices(array $with = []): Collection
    {
        $ids = collect($this->selectedInvoiceIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return new Collection;
        }

        $query = Invoice::query()->whereIn('id', $ids)->orderBy('id');
        if ($with !== []) {
            $query->with($with);
        }

        return $query->get();
    }

    private function selectedInvoiceCount(): int
    {
        return collect($this->selectedInvoiceIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->count();
    }

    /**
     * @return list<array{invoice_id: int, invoice_number: string, company: string, outstanding: float, amount: float}>
     */
    public function sepaPaymentFormRows(): array
    {
        return $this->selectedInvoices(['contact'])
            ->filter(fn (Invoice $invoice): bool => OpenInvoicesReportBuilder::isPayableInvoice($invoice)
                && $invoice->outstandingAmount() > 0)
            ->sortBy('id')
            ->values()
            ->map(function (Invoice $invoice): array {
                $id = (int) $invoice->getKey();
                $outstanding = $invoice->outstandingAmount();
                $amount = round((float) ($this->paymentAmounts[(string) $id] ?? $outstanding), 2);
                if ($amount <= 0) {
                    $amount = $outstanding;
                }
                if ($amount > $outstanding) {
                    $amount = $outstanding;
                }

                return [
                    'invoice_id' => $id,
                    'invoice_number' => app(InvoiceSepaExporter::class)->invoiceLabel($invoice),
                    'company' => trim((string) ($invoice->contact?->company_name ?? '')) ?: '—',
                    'outstanding' => $outstanding,
                    'amount' => $amount,
                ];
            })
            ->all();
    }

    /**
     * @param  list<array{invoice_id?: mixed, amount?: mixed}>|null  $paymentRows
     */
    public function makeBankPayment(?array $paymentRows = null): ?StreamedResponse
    {
        $rows = collect($paymentRows ?? [])
            ->map(function (array $row): ?array {
                $invoiceId = (int) ($row['invoice_id'] ?? 0);
                $amount = round((float) ($row['amount'] ?? 0), 2);

                if ($invoiceId < 1 || $amount <= 0) {
                    return null;
                }

                return [
                    'invoice_id' => $invoiceId,
                    'amount' => $amount,
                ];
            })
            ->filter()
            ->values();

        if ($rows->isEmpty()) {
            // Fallback: selected invoices at full outstanding (e.g. legacy callers).
            $rows = collect($this->sepaPaymentFormRows())
                ->map(fn (array $row): array => [
                    'invoice_id' => (int) $row['invoice_id'],
                    'amount' => (float) $row['amount'],
                ])
                ->values();
        }

        if ($rows->isEmpty()) {
            Notification::make()
                ->title('Nothing to pay')
                ->body('Select unpaid supplier invoices and set an amount greater than zero.')
                ->warning()
                ->send();

            return null;
        }

        $ids = $rows->pluck('invoice_id')->unique()->values()->all();
        $amountsByInvoiceId = $rows
            ->mapWithKeys(fn (array $row): array => [(int) $row['invoice_id'] => (float) $row['amount']])
            ->all();

        $invoices = Invoice::query()
            ->with('contact')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->filter(fn (Invoice $invoice): bool => OpenInvoicesReportBuilder::isPayableInvoice($invoice))
            ->values();

        if ($invoices->isEmpty()) {
            Notification::make()
                ->title('Nothing to pay')
                ->body('Select unpaid supplier invoices and set an amount greater than zero.')
                ->warning()
                ->send();

            return null;
        }

        try {
            $xml = app(InvoiceSepaExporter::class)->buildXml(
                $invoices,
                null,
                null,
                $amountsByInvoiceId,
            );
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not generate SEPA payment')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        }

        $filename = 'sepa-invoices-'.now()->format('Ymd-His').'.xml';

        ActivityLogger::logReportDownloaded('SEPA invoice payment', 'xml', properties: [
            'file_name' => $filename,
            'invoice_ids' => $invoices->modelKeys(),
            'amounts' => $amountsByInvoiceId,
            'count' => $invoices->count(),
        ]);

        return response()->streamDownload(function () use ($xml): void {
            echo $xml;
        }, $filename, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    public function exportSelectedExcel(): ?StreamedResponse
    {
        $ids = collect($this->selectedInvoiceIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            Notification::make()
                ->title('No invoice selected')
                ->body('Select at least one invoice, then try again.')
                ->warning()
                ->send();

            return null;
        }

        $invoices = $this->selectedInvoices([
            'contact',
            'order.user',
            'incomeType',
            'expenseType',
        ])->sortBy(fn (Invoice $invoice): int => array_search((int) $invoice->getKey(), $ids, true) ?: 0)
            ->values();

        if ($invoices->isEmpty()) {
            Notification::make()
                ->title('No invoice selected')
                ->warning()
                ->send();

            return null;
        }

        $fileName = 'invoices-'.now()->format('Ymd-His').'.xls';

        ActivityLogger::logReportDownloaded('Invoices Excel export', 'xls', properties: [
            'file_name' => $fileName,
            'invoice_ids' => $invoices->modelKeys(),
            'count' => $invoices->count(),
        ]);

        $headers = [
            'ID',
            'Counterpart',
            'Country',
            'Invoice no',
            'Invoice date',
            'Type',
            'Category',
            'Currency',
            'Sum without VAT',
            'VAT',
            'Sum inc. VAT',
            'Paid amount',
            'Outstanding',
            'Payment status',
            'CMR',
            'Packing slip',
            'Waybill / packing code',
            'Comment',
        ];

        $rows = $invoices->map(function (Invoice $invoice): array {
            $kind = $invoice->financeCategoryKind();
            $typeLabel = match ($kind) {
                'income' => 'Income',
                'expense' => 'Expense',
                Invoice::OWN_ACCOUNT_FILTER => Invoice::OWN_ACCOUNT_LABEL,
                default => '',
            };
            $category = Invoice::financeCategoryLabel($invoice->storedFinanceTypeValue())
                ?? $invoice->incomeType?->name
                ?? $invoice->expenseType?->name
                ?? '';

            $paymentStatus = $invoice->isFullyPaid()
                ? 'Paid'
                : ($invoice->isPartlyPaid() ? 'Partly paid' : 'Unpaid');

            $cmr = match (true) {
                $invoice->isHistoricalRecord() => 'History',
                $invoice->isMissingCmrDocument() => 'Missing',
                $invoice->requiresCmrDocument() => 'Attached',
                default => 'Not required',
            };

            $packingSlip = match (true) {
                $invoice->hasPackingSlipDocuments() => implode('; ', array_map(
                    fn (array $file): string => $invoice->additionalDocumentLabel($file),
                    $invoice->packingSlipDocuments(),
                )),
                $invoice->isMissingPackingSlipDocument() => 'Missing',
                $invoice->requiresPackingSlipDocument() => 'Attached',
                default => 'Not required',
            };

            $country = trim((string) (
                $invoice->contact?->company_country
                ?: $invoice->order?->user?->company_country
                ?: ''
            ));

            return [
                (string) $invoice->getKey(),
                $invoice->counterpartLabel(),
                $country,
                $invoice->displayNumber(),
                optional($invoice->invoice_date)->format('Y-m-d') ?? '',
                $typeLabel,
                $category,
                $invoice->currencyCode(),
                number_format((float) $invoice->sum_without_vat, 2, '.', ''),
                number_format((float) $invoice->vat, 2, '.', ''),
                number_format((float) $invoice->sum_inc_vat, 2, '.', ''),
                number_format((float) ($invoice->paid_amount ?? 0), 2, '.', ''),
                number_format($invoice->outstandingAmount(), 2, '.', ''),
                $paymentStatus,
                $cmr,
                $packingSlip,
                (string) ($invoice->packingSlipCode() ?? ''),
                (string) ($invoice->comment ?? ''),
            ];
        })->all();

        return response()->streamDownload(function () use ($headers, $rows): void {
            echo "\xEF\xBB\xBF";
            echo '<table border="1"><thead><tr>';
            foreach ($headers as $header) {
                echo '<th>'.e($header).'</th>';
            }
            echo '</tr></thead><tbody>';

            foreach ($rows as $row) {
                echo '<tr>';
                foreach ($row as $cell) {
                    echo '<td>'.e((string) $cell).'</td>';
                }
                echo '</tr>';
            }

            echo '</tbody></table>';
        }, $fileName, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
        ]);
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('filters')
            ->components([
                Grid::make(12)
                    ->schema([
                        Select::make('contact_id')
                            ->label('Counterpart')
                            ->options(fn (): array => Contact::query()->orderBy('company_name')->pluck('company_name', 'id')->all())
                            ->searchable()
                            ->preload()
                            ->placeholder('All counterparts')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 12, 'md' => 5]),

                        TextInput::make('invoice_number')
                            ->label('Invoice no')
                            ->placeholder('Number or ID…')
                            ->live(debounce: 400)
                            ->columnSpan(['default' => 12, 'md' => 4]),

                        Select::make('month')
                            ->label('Month')
                            ->options(fn (): array => $this->monthFilterOptions())
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 12, 'md' => 3]),
                    ]),

                Grid::make(12)
                    ->schema([
                        Select::make('finance_kind')
                            ->label('Type')
                            ->options([
                                'income' => 'Income',
                                'expense' => 'Expense',
                                Invoice::OWN_ACCOUNT_FILTER => Invoice::OWN_ACCOUNT_LABEL,
                                'missing' => 'Missing category',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                                if ($state === 'missing') {
                                    $set('finance_type', null);
                                    // Review gaps across the whole ledger, not only the current month.
                                    $set('month', 'any');

                                    return;
                                }

                                if ($state === Invoice::OWN_ACCOUNT_FILTER) {
                                    $set('finance_type', Invoice::OWN_ACCOUNT_FILTER);

                                    return;
                                }

                                $type = $get('finance_type');
                                if (! filled($type) || $state === null) {
                                    return;
                                }

                                if ($type === Invoice::OWN_ACCOUNT_FILTER) {
                                    $set('finance_type', null);

                                    return;
                                }

                                $prefix = str_starts_with((string) $type, 'income:') ? 'income' : 'expense';
                                if ($state !== $prefix) {
                                    $set('finance_type', null);
                                }
                            })
                            ->columnSpan(['default' => 6, 'md' => 3]),

                        Select::make('finance_type')
                            ->label('Category')
                            ->options(fn (): array => Invoice::financeCategorySelectOptions())
                            ->searchable()
                            ->preload()
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->visible(fn (Get $get): bool => ($get('finance_kind') ?? null) !== 'missing')
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                if (! filled($state)) {
                                    return;
                                }

                                if ($state === Invoice::OWN_ACCOUNT_FILTER) {
                                    $set('finance_kind', Invoice::OWN_ACCOUNT_FILTER);

                                    return;
                                }

                                $set(
                                    'finance_kind',
                                    str_starts_with($state, 'income:') ? 'income' : 'expense',
                                );
                            })
                            ->columnSpan(['default' => 6, 'md' => 3]),

                        Select::make('customer_market')
                            ->label('Market')
                            ->options([
                                'lithuania' => 'Lithuania',
                                'export' => 'Export',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 3]),

                        Select::make('customer_country')
                            ->label('Country')
                            ->options(fn (): array => OriginCountry::options())
                            ->searchable()
                            ->preload()
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 3]),
                    ]),

                Grid::make(12)
                    ->schema([
                        Select::make('payment_status')
                            ->label('Payment')
                            ->options([
                                'paid' => 'Paid',
                                'partly_paid' => 'Partly paid',
                                'unpaid' => 'Not paid',
                                'suggested' => 'Suggested bank payment',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 3]),

                        Select::make('cmr')
                            ->label('CMR')
                            ->options([
                                'missing' => 'Missing (export)',
                                'attached' => 'Attached (export)',
                                'history' => 'History (no CMR needed)',
                                'not_required' => 'Not required (LT)',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 3]),

                        Select::make('packing_slip')
                            ->label('Packing slip')
                            ->options([
                                'missing' => 'Missing (goods sales)',
                                'attached' => 'Attached (goods sales)',
                                'with' => 'Has packing slip',
                                'without' => 'No packing slip',
                                'not_required' => 'Not required',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 3]),

                        TextInput::make('packing_slip_code')
                            ->label('Waybill / packing code')
                            ->placeholder('Search code…')
                            ->live(debounce: 400)
                            ->columnSpan(['default' => 6, 'md' => 3]),

                        Select::make('comment')
                            ->label('Comment')
                            ->options([
                                'with' => 'With comment',
                                'without' => 'No comment',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 3]),

                        Select::make('draft_status')
                            ->label('Review')
                            ->options([
                                'draft' => 'Needs review',
                                'published' => 'Confirmed only',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 3]),

                        Select::make('private_provider')
                            ->label('Private provider')
                            ->options([
                                '1' => 'Yes',
                                '0' => 'No',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->columnSpan(['default' => 6, 'md' => 3]),
                    ]),
            ]);
    }

    public function regeneratePdf(int $invoiceId): void
    {
        $invoice = Invoice::query()->findOrFail($invoiceId);

        try {
            InvoicePdfGenerator::refreshSalesInvoicePdf($invoice);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('PDF could not be generated')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Invoice PDF regenerated')
            ->success()
            ->send();
    }

    /**
     * Open existing SharePoint PDF, or generate one for sales invoices and return the URL.
     */
    #[Renderless]
    public function openOrGenerateSharepointPdf(int $invoiceId): ?string
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $url = $invoice->primarySharepointUrl();
        if ($url !== null) {
            return $url;
        }

        if (! $invoice->looksLikeSalesInvoice() && $invoice->order_id === null) {
            Notification::make()
                ->title('No SharePoint file')
                ->body('This invoice has no PDF on SharePoint yet.')
                ->warning()
                ->send();

            return null;
        }

        try {
            InvoicePdfGenerator::refreshSalesInvoicePdf($invoice);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('PDF could not be generated')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        }

        $url = $invoice->fresh()?->primarySharepointUrl();
        if ($url === null) {
            Notification::make()
                ->title('PDF generated, but SharePoint link is missing')
                ->warning()
                ->send();

            return null;
        }

        return $url;
    }

    public function sendInvoiceEmailAction(): Action
    {
        return Action::make('sendInvoiceEmail')
            ->modalHeading('Send invoice email')
            ->modalSubmitActionLabel('Send email')
            ->schema([
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->maxLength(255),

                TextInput::make('subject')
                    ->label('Subject')
                    ->required()
                    ->maxLength(255),

                Select::make('invoice_language')
                    ->label('Invoice language')
                    ->options(InvoiceLanguage::options())
                    ->native(false)
                    ->required(),

                Textarea::make('body')
                    ->label('Text')
                    ->rows(10)
                    ->required()
                    ->columnSpanFull(),

                Checkbox::make('attach_invoice')
                    ->label('Attach invoice')
                    ->default(true),
            ])
            ->fillForm(function (array $arguments): array {
                $invoice = $this->resolveInvoiceForEmail($arguments['invoiceId'] ?? null);

                return [
                    'email' => InvoiceMailer::defaultRecipientEmail($invoice) ?? '',
                    'subject' => InvoiceMailer::defaultSubject($invoice),
                    'invoice_language' => InvoiceLanguage::normalize($invoice->order?->user?->invoice_language)->value,
                    'body' => InvoiceMailer::defaultBody($invoice),
                    'attach_invoice' => true,
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $invoice = $this->resolveInvoiceForEmail($arguments['invoiceId'] ?? null);

                try {
                    InvoiceMailer::send(
                        $invoice,
                        (string) ($data['email'] ?? ''),
                        (string) ($data['subject'] ?? ''),
                        (string) ($data['body'] ?? ''),
                        (bool) ($data['attach_invoice'] ?? false),
                        InvoiceLanguage::normalize($data['invoice_language'] ?? null),
                    );
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title('Email was not sent')
                        ->body($exception->getMessage())
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Invoice email sent')
                    ->success()
                    ->send();
            });
    }

    public function linkBankPaymentAction(): Action
    {
        return Action::make('linkBankPayment')
            ->modalHeading(function (array $arguments): string {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);

                return 'Link bank payment — '.$invoice->displayNumber();
            })
            ->modalSubmitActionLabel('Link')
            ->modalCancelActionLabel('Cancel')
            ->modalWidth('xl')
            ->schema([
                Select::make('transaction_id')
                    ->label('Bank payment')
                    ->helperText('Same links as on Bank statements. Search by counterpart, description, or amount.')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false)
                    ->options(function (): array {
                        $invoiceId = $this->getMountedAction()?->getArguments()['invoiceId'] ?? null;
                        $invoice = $this->resolveInvoiceRecord($invoiceId);

                        return BankStatementInvoiceMatcher::pickerOptionsForInvoice($invoice);
                    })
                    ->getSearchResultsUsing(function (string $search): array {
                        $invoiceId = $this->getMountedAction()?->getArguments()['invoiceId'] ?? null;
                        $invoice = is_numeric($invoiceId) ? Invoice::query()->find((int) $invoiceId) : null;

                        return BankStatementInvoiceMatcher::searchUnlinkedTransactions($search, $invoice);
                    })
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (! is_numeric($value)) {
                            return null;
                        }

                        $transaction = BankStatementTransaction::query()->find((int) $value);

                        return $transaction
                            ? BankStatementInvoiceMatcher::transactionPickerLabel($transaction)
                            : null;
                    })
                    ->columnSpanFull(),
            ])
            ->fillForm(function (array $arguments): array {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);
                $suggested = BankStatementInvoiceMatcher::suggestTransactionsForInvoice($invoice, 1)->first();

                return [
                    'transaction_id' => $suggested?->getKey(),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);
                $transactionId = $data['transaction_id'] ?? null;

                if (! is_numeric($transactionId)) {
                    Notification::make()
                        ->title('Select a bank payment')
                        ->danger()
                        ->send();

                    return;
                }

                $transaction = BankStatementTransaction::query()->find((int) $transactionId);
                if ($transaction === null) {
                    Notification::make()
                        ->title('Bank payment not found')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    BankStatementInvoiceMatcher::link($transaction, $invoice);
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title('Bank payment was not linked')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Bank payment linked')
                    ->body(BankStatementInvoiceMatcher::transactionPickerLabel($transaction->fresh() ?? $transaction))
                    ->success()
                    ->send();
            });
    }

    public function unlinkBankPayment(int $invoiceId, int $transactionId): void
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $transaction = BankStatementTransaction::query()
            ->with('invoices')
            ->find($transactionId);

        if ($transaction === null) {
            Notification::make()
                ->title('Bank payment not found')
                ->danger()
                ->send();

            return;
        }

        BankStatementInvoiceMatcher::unlinkInvoice($transaction, $invoice);

        Notification::make()
            ->title('Bank payment unlinked')
            ->success()
            ->send();
    }

    public function confirmSuggestedBankPayment(int $invoiceId): void
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $suggested = BankStatementInvoiceMatcher::suggestTransactionsForInvoice($invoice, 1)->first();

        if ($suggested === null) {
            Notification::make()
                ->title('No suggested bank payment')
                ->warning()
                ->send();

            return;
        }

        try {
            BankStatementInvoiceMatcher::link($suggested, $invoice);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Bank payment was not linked')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Bank payment linked')
            ->body(BankStatementInvoiceMatcher::transactionPickerLabel($suggested->fresh() ?? $suggested))
            ->success()
            ->send();
    }

    public function scanAndMarkPaid(): void
    {
        @set_time_limit(300);

        $this->forgetInvoicesListCache();

        $scanFilters = $this->filters ?? [];
        unset($scanFilters['payment_status']);
        $this->filters = $scanFilters;
        $this->includePaymentSuggestions = false;

        $invoices = $this->getInvoices()
            ->filter(fn ($invoice): bool => $invoice instanceof Invoice && ! $invoice->isFullyPaid())
            ->values();

        $result = BankStatementInvoiceMatcher::autoLinkUnpaidInvoices($invoices);

        $this->forgetInvoicesListCache();
        $this->includePaymentSuggestions = false;

        if ($result['linked'] === 0) {
            Notification::make()
                ->title('No payments marked')
                ->body(
                    $result['scanned'] === 0
                        ? 'No unpaid invoices in the current filters.'
                        : 'Scanned '.$result['scanned'].' unpaid invoice(s); no confident bank matches.'
                )
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Payments marked')
            ->body($result['linked'].' invoice(s) linked from bank statements and marked paid (of '.$result['scanned'].' unpaid scanned).')
            ->success()
            ->send();
    }

    public function scanSuggestedPayments(): void
    {
        $this->forgetInvoicesListCache();

        $scanFilters = $this->filters ?? [];
        unset($scanFilters['payment_status']);
        $this->filters = $scanFilters;
        $this->includePaymentSuggestions = true;

        $invoices = $this->getInvoices();

        $suggestedCount = $invoices
            ->filter(fn ($invoice): bool => $invoice instanceof Invoice
                && $invoice->relationLoaded('suggestedBankPayment')
                && $invoice->getRelation('suggestedBankPayment') !== null)
            ->count();

        if ($suggestedCount === 0) {
            $this->includePaymentSuggestions = false;
            $cleared = [
                ...($this->filters ?? []),
                'payment_status' => null,
            ];
            $this->filters = $cleared;
            $this->filtersForm->fill($cleared);
            $this->forgetInvoicesListCache();

            Notification::make()
                ->title('No suggested payments found')
                ->body('No confident bank-payment matches for unpaid invoices in the current month/filters.')
                ->warning()
                ->send();

            return;
        }

        $nextFilters = [
            ...($this->filters ?? []),
            'payment_status' => 'suggested',
        ];
        $this->filters = $nextFilters;
        $this->filtersForm->fill($nextFilters);

        // Reuse the already-matched rows for the follow-up render (avoid a second suggestFor).
        $matched = $invoices
            ->filter(fn ($invoice): bool => $invoice instanceof Invoice
                && $invoice->relationLoaded('suggestedBankPayment')
                && $invoice->getRelation('suggestedBankPayment') !== null)
            ->values();
        $this->filteredRowCount = $matched->count();
        $this->invoicesListCache = $matched;
        $this->invoicesListCacheKey = $this->invoicesListCacheKeyFor();

        Notification::make()
            ->title('Suggested payments ready')
            ->body($suggestedCount.' invoice'.($suggestedCount === 1 ? '' : 's').' can be linked. Review each row or use Confirm suggested.')
            ->success()
            ->send();
    }

    public function confirmAllSuggestedPayments(): void
    {
        $this->includePaymentSuggestions = true;
        $this->forgetInvoicesListCache();

        $invoices = $this->getInvoices()
            ->filter(fn ($invoice): bool => $invoice instanceof Invoice
                && $invoice->relationLoaded('suggestedBankPayment')
                && $invoice->getRelation('suggestedBankPayment') !== null)
            ->values();

        if ($invoices->isEmpty()) {
            Notification::make()
                ->title('Nothing was linked')
                ->body('Run Scan for payments first, or confirm suggestions one by one.')
                ->warning()
                ->send();

            return;
        }

        $linked = 0;

        foreach ($invoices as $row) {
            if (! $row instanceof Invoice) {
                continue;
            }

            /** @var BankStatementTransaction|null $transaction */
            $transaction = $row->getRelation('suggestedBankPayment');
            if ($transaction === null || $row->isFullyPaid()) {
                continue;
            }

            try {
                BankStatementInvoiceMatcher::link($transaction, $row);
                $linked++;
            } catch (Throwable) {
                // Skip conflicts; remaining suggestions stay available after refresh.
            }
        }

        if ($linked === 0) {
            Notification::make()
                ->title('Nothing was linked')
                ->body('Suggestions may already be linked or no longer match.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Suggested payments saved')
            ->body($linked.' invoice(s) linked to bank payments.')
            ->success()
            ->send();
    }

    public function markInvoicePaid(int $invoiceId): void
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);

        if ($invoice->isFullyPaid()) {
            return;
        }

        $invoice->markFullyPaid();

        Notification::make()
            ->title('Marked as paid')
            ->body($invoice->displayNumber().' · '.Money::format(
                (float) $invoice->paid_amount,
                2,
                $invoice->currencyCode(),
            ))
            ->success()
            ->send();
    }

    public function markInvoiceUnpaid(int $invoiceId): void
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);

        if (! $invoice->isFullyPaid() && ! $invoice->isPartlyPaid()) {
            return;
        }

        $invoice->markUnpaid();

        Notification::make()
            ->title('Marked as unpaid')
            ->body($invoice->displayNumber())
            ->success()
            ->send();
    }

    public function toggleInvoiceHistory(int $invoiceId): void
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $next = ! $invoice->isHistoricalRecord();
        $invoice->forceFill(['is_history' => $next])->save();

        Notification::make()
            ->title($next ? 'Marked as history' : 'History cleared')
            ->body($next
                ? $invoice->displayNumber().' — CMR not required'
                : $invoice->displayNumber())
            ->success()
            ->send();
    }

    public function uploadAdditionalDocumentsAction(): Action
    {
        return Action::make('uploadAdditionalDocuments')
            ->modalHeading(function (array $arguments): string {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);
                $label = $invoice->requiresCmrDocument() ? 'CMR' : 'Additional documents';

                return $label.' — '.$invoice->displayNumber();
            })
            ->modalDescription(function (array $arguments): string {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);
                if ($invoice->requiresCmrDocument()) {
                    return 'Upload CMR for this export sale (customer abroad, 0% VAT). Files are stored on SharePoint with this invoice.';
                }

                return 'Upload CMR or other files the customer sent after receiving the goods. Files are stored on SharePoint with this invoice. Not required for LT customers.';
            })
            ->modalSubmitActionLabel('Upload')
            ->schema([
                Placeholder::make('existing_additional_documents')
                    ->label('Current files')
                    ->content(function (): HtmlString {
                        $invoiceId = $this->mountedInvoiceId();
                        if ($invoiceId === null) {
                            return new HtmlString('<span class="text-sm text-gray-500">No files yet.</span>');
                        }

                        return $this->additionalDocumentsListHtml($this->resolveInvoiceRecord($invoiceId));
                    })
                    ->columnSpanFull(),

                FileUpload::make('additional_documents')
                    ->label(fn (): string => ($this->mountedInvoiceId() !== null
                        && $this->resolveInvoiceRecord($this->mountedInvoiceId())->requiresCmrDocument())
                        ? 'CMR file(s)'
                        : 'Additional documents')
                    ->multiple()
                    ->required()
                    ->acceptedFileTypes(self::additionalDocumentMimeTypes())
                    ->maxSize(UploadLimits::MAX_KILOBYTES)
                    ->disk('public')
                    ->directory('invoices/additional')
                    ->storeFileNamesIn('additional_document_names')
                    ->helperText(UploadLimits::withExistingNote('PDF or images. Stored on SharePoint. Existing files are kept.'))
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, array $arguments): void {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);

                try {
                    $count = $this->storeAdditionalDocuments(
                        $invoice,
                        $data['additional_documents'] ?? [],
                        $data['additional_document_names'] ?? [],
                    );
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title('CMR / documents were not uploaded')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                if ($count < 1) {
                    Notification::make()
                        ->title('No files selected')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($count.' document(s) uploaded to SharePoint')
                    ->success()
                    ->send();
            });
    }

    public function uploadPackingSlipDocumentsAction(): Action
    {
        return Action::make('uploadPackingSlipDocuments')
            ->modalHeading(function (array $arguments): string {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);

                return 'Packing slip — '.$invoice->displayNumber();
            })
            ->modalDescription('Upload packing slip (pakavimo lapas). Files are stored on SharePoint with this invoice.')
            ->modalSubmitActionLabel('Save')
            ->fillForm(function (array $arguments): array {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);

                return [
                    'packing_slip_code' => $invoice->packingSlipCode(),
                ];
            })
            ->schema([
                TextInput::make('packing_slip_code')
                    ->label('Važtaraščio/pakavimo lapo kodas')
                    ->maxLength(120)
                    ->helperText('Shown on the sales invoice PDF.')
                    ->columnSpanFull(),

                Placeholder::make('existing_packing_slip_documents')
                    ->label('Current files')
                    ->content(function (): HtmlString {
                        $invoiceId = $this->mountedInvoiceId();
                        if ($invoiceId === null) {
                            return new HtmlString('<span class="text-sm text-gray-500">No packing slips yet.</span>');
                        }

                        return $this->packingSlipDocumentsListHtml($this->resolveInvoiceRecord($invoiceId));
                    })
                    ->columnSpanFull(),

                FileUpload::make('packing_slip_documents')
                    ->label('Packing slip file(s)')
                    ->multiple()
                    ->acceptedFileTypes(self::additionalDocumentMimeTypes())
                    ->maxSize(UploadLimits::MAX_KILOBYTES)
                    ->disk('public')
                    ->directory('invoices/packing-slips')
                    ->storeFileNamesIn('packing_slip_document_names')
                    ->helperText(UploadLimits::withExistingNote('PDF or images. Stored on SharePoint. Existing files are kept. Optional if you only update the code.'))
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, array $arguments): void {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);
                $code = filled($data['packing_slip_code'] ?? null)
                    ? trim((string) $data['packing_slip_code'])
                    : null;

                if ((string) ($invoice->packing_slip_code ?? '') !== (string) ($code ?? '')) {
                    $invoice->forceFill(['packing_slip_code' => $code])->save();
                }

                $count = 0;
                try {
                    $count = $this->storePackingSlipDocuments(
                        $invoice,
                        $data['packing_slip_documents'] ?? [],
                        $data['packing_slip_document_names'] ?? [],
                    );
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title('Packing slip was not uploaded')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                if ($count < 1 && $code === null && ! $invoice->hasPackingSlipCode()) {
                    Notification::make()
                        ->title('Nothing to save')
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($count > 0
                        ? $count.' packing slip(s) uploaded to SharePoint'
                        : 'Packing code saved')
                    ->success()
                    ->send();
            });
    }

    public function invoiceQuickViewAction(): Action
    {
        return Action::make('invoiceQuickView')
            ->modalHeading(function (array $arguments): string {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);

                return 'Invoice'.(filled($invoice->invoice_number) ? ' '.$invoice->invoice_number : ' #'.$invoice->getKey());
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalWidth('5xl')
            ->extraModalFooterActions(fn (array $arguments): array => [
                Action::make('editFromQuickView')
                    ->label('Full edit')
                    ->icon('heroicon-o-pencil-square')
                    ->color('primary')
                    ->action(function () use ($arguments): void {
                        $invoiceId = (int) ($arguments['invoiceId'] ?? 0);
                        if ($invoiceId <= 0) {
                            return;
                        }

                        $this->replaceMountedAction('invoiceDetails', ['invoiceId' => $invoiceId]);
                    }),
            ])
            ->modalContent(function (array $arguments): HtmlString {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);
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
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);

                return 'Edit invoice'.(filled($invoice->invoice_number) ? ' — '.$invoice->invoice_number : ' #'.$invoice->getKey());
            })
            ->modalSubmitActionLabel(function (array $arguments): string {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);

                return $invoice->isDraft() ? 'Confirm & publish' : 'Save';
            })
            ->modalCancelActionLabel('Cancel')
            ->modalWidth('5xl')
            ->extraModalFooterActions(function (): array {
                $actions = [];
                $invoiceId = $this->mountedInvoiceId();
                $invoice = $invoiceId !== null ? $this->resolveInvoiceRecord($invoiceId) : null;
                $fileUrl = $invoice?->primarySharepointUrl();

                if (filled($fileUrl)) {
                    $actions[] = Action::make('openSharepointFile')
                        ->label('Open on SharePoint')
                        ->icon('heroicon-o-document-text')
                        ->url((string) $fileUrl)
                        ->openUrlInNewTab();
                }

                if ($invoice !== null && filled($invoice->order_id)) {
                    $actions[] = Action::make('openOrder')
                        ->label('Open order')
                        ->icon('heroicon-o-shopping-bag')
                        ->url(OrderResource::getUrl('edit', ['record' => $invoice->order_id]))
                        ->openUrlInNewTab();

                    $actions[] = Action::make('unlinkOrder')
                        ->label('Unlink order')
                        ->icon('heroicon-o-link-slash')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->modalHeading('Unlink this invoice from the order?')
                        ->modalDescription('The invoice stays in the list as a standalone sales invoice. The order is kept; only the link is removed. Shopping-bag / Open order will disappear.')
                        ->modalSubmitActionLabel('Unlink order')
                        ->action(function (): void {
                            $invoiceId = $this->mountedInvoiceId();
                            if ($invoiceId === null) {
                                return;
                            }

                            $record = $this->resolveInvoiceRecord($invoiceId);
                            if (! filled($record->order_id)) {
                                return;
                            }

                            $record->forceFill(['order_id' => null])->save();

                            Notification::make()
                                ->title('Order unlinked')
                                ->body('Invoice '.$record->displayNumber().' is now a standalone invoice.')
                                ->success()
                                ->send();
                        });
                }

                $actions[] = Action::make('deleteInvoice')
                    ->label('Delete')
                    ->color('danger')
                    ->icon('heroicon-o-trash')
                    ->requiresConfirmation()
                    ->modalHeading('Delete invoice?')
                    ->modalDescription('The invoice will be removed from lists. Linked bank payments will be unlinked.')
                    ->modalSubmitActionLabel('Delete')
                    ->cancelParentActions()
                    ->action(function (): void {
                        $invoiceId = $this->mountedInvoiceId();
                        if ($invoiceId === null) {
                            return;
                        }

                        $this->softDeleteInvoice($invoiceId);

                        // Close edit + confirmation modals so Livewire does not
                        // re-resolve the soft-deleted invoice (findOrFail → 404).
                        $this->mountedActions = [];
                        $this->cachedMountedActions = null;
                    });

                return $actions;
            })
            ->schema([
                View::make('filament.admin.components.invoice-details-header')
                    ->viewData(function (self $livewire): array {
                        try {
                            return $livewire->invoiceDetailsHeaderData();
                        } catch (Throwable) {
                            return [
                                'issuer' => [
                                    'name' => null,
                                    'companyId' => null,
                                    'vat' => null,
                                    'address' => null,
                                    'email' => null,
                                    'phone' => null,
                                ],
                                'customer' => [
                                    'name' => null,
                                    'companyName' => null,
                                    'companyId' => null,
                                    'vat' => null,
                                    'address' => null,
                                    'email' => null,
                                    'phone' => null,
                                ],
                                'invoiceNumber' => '',
                                'invoiceDate' => '',
                                'orderNumber' => null,
                                'customerOrderNumber' => null,
                                'lines' => [],
                                'subtotal' => 0,
                                'shipping' => 0,
                                'sumWithoutVat' => 0,
                                'vat' => 0,
                                'sumIncVat' => 0,
                                'hasOrderTotals' => false,
                                'currency' => 'EUR',
                                'currencyOptions' => [],
                                'editable' => false,
                                'invoiceId' => 0,
                                'fileUrl' => null,
                                'ltFileUrl' => null,
                                'enFileUrl' => null,
                                'orderEditUrl' => null,
                            ];
                        }
                    })
                    ->columnSpanFull(),

                Section::make('Assignment')
                    ->description('Who the invoice belongs to, and optional project.')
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

                        Select::make('project_id')
                            ->label('Project')
                            ->options(function (Get $get): array {
                                $selectedId = filled($get('project_id')) ? (int) $get('project_id') : null;

                                return Project::query()
                                    ->orderBy('name')
                                    ->where(function ($query) use ($selectedId): void {
                                        $query->where('archived', false);
                                        if ($selectedId !== null && $selectedId > 0) {
                                            $query->orWhere('id', $selectedId);
                                        }
                                    })
                                    ->get()
                                    ->mapWithKeys(fn (Project $project): array => [
                                        $project->getKey() => $project->label(),
                                    ])
                                    ->all();
                            })
                            ->getOptionLabelUsing(fn ($value): ?string => filled($value)
                                ? Project::query()->find($value)?->label()
                                : null)
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->placeholder('None')
                            ->native(false),
                    ])
                    ->columns(2)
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

                        Select::make('vat_rate_id')
                            ->label('PVM / VAT classificator')
                            ->helperText('Defaults from the customer; change here only for this invoice.')
                            ->options(fn (): array => $this->vatRateSelectOptions())
                            ->searchable()
                            ->preload()
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                                $rate = filled($state) ? VatRate::query()->find((int) $state) : null;
                                $net = round((float) ($get('sum_without_vat') ?? 0), 2);
                                [, $vat, $total] = VatRateResolver::calculateFromNet($net, $rate);
                                $set('vat', (float) $vat);
                                $set('deductible_vat', (float) $vat);
                                $set('sum_inc_vat', (float) $total);
                                if (Invoice::amountsAreFullyPaid($get('paid_amount'), $total)) {
                                    $set('paid', true);
                                }
                                $this->syncInvoiceEuroConversionFields($get, $set);
                            })
                            ->columnSpanFull(),

                        TextInput::make('sum_without_vat')
                            ->label('Sum without VAT')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                                $rate = filled($get('vat_rate_id'))
                                    ? VatRate::query()->find((int) $get('vat_rate_id'))
                                    : null;
                                $net = round((float) ($state ?? 0), 2);
                                [, $vat, $total] = VatRateResolver::calculateFromNet($net, $rate);
                                $set('vat', (float) $vat);
                                $set('deductible_vat', (float) $vat);
                                $set('sum_inc_vat', (float) $total);
                                if (Invoice::amountsAreFullyPaid($get('paid_amount'), $total)) {
                                    $set('paid', true);
                                }
                                $this->syncInvoiceEuroConversionFields($get, $set);
                            }),

                        TextInput::make('vat')
                            ->label('VAT')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                $set('deductible_vat', round((float) ($state ?? 0), 2));
                            }),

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
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                                if (Invoice::amountsAreFullyPaid($get('paid_amount'), $state)) {
                                    $set('paid', true);
                                }
                                $this->syncInvoiceEuroConversionFields($get, $set);
                            }),

                        $this->invoiceCurrencyFormField(),

                        ...array_map(
                            static fn ($field) => $field->visible(fn (Get $get): bool => Currency::normalize(
                                is_string($get('currency') ?? null) ? (string) $get('currency') : null,
                            ) !== 'EUR'),
                            $this->invoiceEuroConversionFormFields(),
                        ),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),

                Section::make('Payment')
                    ->description('Due term and settlement.')
                    ->schema([
                        ...$this->invoicePaymentFormFields(
                            fn (Get $get): float => round((float) ($get('sum_inc_vat') ?? $this->mountedInvoiceTotalToPay()), 2),
                        ),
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

                Section::make('Documents')
                    ->description('CMR, packing slips, and other attachments. Existing SharePoint files are kept.')
                    ->schema([
                        Placeholder::make('existing_additional_documents')
                            ->label('CMR / additional')
                            ->content(function (): HtmlString {
                                $invoiceId = $this->mountedInvoiceId();
                                if ($invoiceId === null) {
                                    return new HtmlString('<span class="text-sm text-gray-500">No files yet.</span>');
                                }

                                return $this->additionalDocumentsListHtml($this->resolveInvoiceRecord($invoiceId));
                            })
                            ->columnSpanFull(),

                        FileUpload::make('additional_documents')
                            ->label('Add CMR / additional files')
                            ->multiple()
                            ->acceptedFileTypes(self::additionalDocumentMimeTypes())
                            ->maxSize(UploadLimits::MAX_KILOBYTES)
                            ->disk('public')
                            ->directory('invoices/additional')
                            ->storeFileNamesIn('additional_document_names')
                            ->columnSpanFull(),

                        TextInput::make('packing_slip_code')
                            ->label('Važtaraščio/pakavimo lapo kodas')
                            ->maxLength(120)
                            ->helperText('Shown on the sales invoice PDF.')
                            ->columnSpanFull(),

                        Placeholder::make('existing_packing_slip_documents')
                            ->label('Packing slips')
                            ->content(function (): HtmlString {
                                $invoiceId = $this->mountedInvoiceId();
                                if ($invoiceId === null) {
                                    return new HtmlString('<span class="text-sm text-gray-500">No packing slips yet.</span>');
                                }

                                return $this->packingSlipDocumentsListHtml($this->resolveInvoiceRecord($invoiceId));
                            })
                            ->columnSpanFull(),

                        FileUpload::make('packing_slip_documents')
                            ->label('Add packing slip')
                            ->multiple()
                            ->acceptedFileTypes(self::additionalDocumentMimeTypes())
                            ->maxSize(UploadLimits::MAX_KILOBYTES)
                            ->disk('public')
                            ->directory('invoices/packing-slips')
                            ->storeFileNamesIn('packing_slip_document_names')
                            ->columnSpanFull(),
                    ])
                    ->collapsed()
                    ->columnSpanFull(),

                Section::make('Ledger')
                    ->description('Debit and credit lines must balance.')
                    ->schema([
                        Actions::make([
                            Action::make('addDefaultLines')
                                ->label('Prefill ledger')
                                ->icon('heroicon-o-queue-list')
                                ->color('gray')
                                ->button()
                                ->action(function (Get $get, Set $set): void {
                                    $invoice = $this->resolveInvoiceRecord($this->mountedInvoiceId());
                                    $set('lines', InvoiceDefaultFinanceLines::buildForFormFromState($invoice, [
                                        'finance_type' => $get('finance_type'),
                                        'sum_without_vat' => $get('sum_without_vat'),
                                        'vat' => $get('vat'),
                                        'sum_inc_vat' => $get('sum_inc_vat'),
                                    ]));

                                    Notification::make()
                                        ->title('Ledger prefilled')
                                        ->body('Based on the current category and amounts. Save the invoice to keep the lines.')
                                        ->success()
                                        ->send();
                                }),

                            Action::make('addExtraLine')
                                ->label('Add line')
                                ->icon('heroicon-o-plus')
                                ->color('gray')
                                ->button()
                                ->action(function (Get $get, Set $set): void {
                                    $lines = $get('lines') ?? [];

                                    if (! is_array($lines)) {
                                        $lines = [];
                                    }

                                    $lines[(string) Str::uuid()] = [
                                        'name' => '',
                                        'invoice_code_id' => null,
                                        'name_select' => null,
                                        'debit' => 0,
                                        'credit' => 0,
                                    ];

                                    $set('lines', $lines);
                                }),
                        ])->columnSpanFull(),

                        Repeater::make('lines')
                            ->label('Lines')
                            ->table([
                                TableColumn::make('Code')
                                    ->width('9rem'),
                                TableColumn::make('Name'),
                                TableColumn::make('Debit')
                                    ->alignment(Alignment::End)
                                    ->width('9rem'),
                                TableColumn::make('Credit')
                                    ->alignment(Alignment::End)
                                    ->width('9rem'),
                            ])
                            ->schema([
                                Select::make('invoice_code_id')
                                    ->label('Code')
                                    ->options(fn (): array => $this->invoiceCodeOptionsByCode())
                                    ->getSearchResultsUsing(fn (string $search): array => $this->invoiceCodeOptionsByCode($search))
                                    ->getOptionLabelUsing(fn ($value): ?string => filled($value)
                                        ? (string) InvoiceCode::query()->whereKey($value)->value('code')
                                        : null)
                                    ->searchable()
                                    ->preload()
                                    ->native(false)
                                    ->live()
                                    ->extraAttributes(function (Get $get): array {
                                        $id = $get('invoice_code_id');
                                        $name = filled($id)
                                            ? InvoiceCode::query()->whereKey($id)->value('name')
                                            : null;

                                        return filled($name)
                                            ? ['class' => 'invoice-code-select', 'title' => (string) $name]
                                            : ['class' => 'invoice-code-select'];
                                    })
                                    ->afterStateUpdated(function (?int $state, Set $set): void {
                                        $this->syncInvoiceCodeSelections($state, $set);
                                    }),

                                Select::make('name_select')
                                    ->label('Name')
                                    ->options(fn (): array => $this->invoiceCodeOptionsByName())
                                    ->getSearchResultsUsing(fn (string $search): array => $this->invoiceCodeOptionsByName($search))
                                    ->getOptionLabelUsing(fn ($value): ?string => filled($value)
                                        ? (string) InvoiceCode::query()->whereKey($value)->value('name')
                                        : null)
                                    ->searchable()
                                    ->preload()
                                    ->native(false)
                                    ->live()
                                    ->dehydrated(false)
                                    ->extraAttributes(function (Get $get): array {
                                        $id = $get('name_select') ?: $get('invoice_code_id');
                                        $code = filled($id)
                                            ? InvoiceCode::query()->whereKey($id)->value('code')
                                            : null;

                                        return filled($code)
                                            ? ['class' => 'invoice-name-select', 'title' => (string) $code]
                                            : ['class' => 'invoice-name-select'];
                                    })
                                    ->afterStateUpdated(function (?int $state, Set $set): void {
                                        $this->syncInvoiceCodeSelections($state, $set);
                                    }),

                                TextInput::make('debit')
                                    ->label('Debit')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->extraInputAttributes(['class' => 'text-right']),

                                TextInput::make('credit')
                                    ->label('Credit')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->extraInputAttributes(['class' => 'text-right']),
                            ])
                            ->defaultItems(1)
                            ->reorderable()
                            ->addable()
                            ->deletable()
                            ->addActionLabel('Add line')
                            ->columnSpanFull(),

                        Placeholder::make('totals')
                            ->hiddenLabel()
                            ->content(function (Get $get): HtmlString {
                                [$creditTotal, $debitTotal, $balanced] = $this->financeLineTotals($get('lines') ?? []);

                                $debitLabel = number_format($debitTotal, 2, ',', ' ');
                                $creditLabel = number_format($creditTotal, 2, ',', ' ');
                                $rowClass = $balanced
                                    ? 'invoice-ledger-total invoice-ledger-total--ok'
                                    : 'invoice-ledger-total invoice-ledger-total--bad';

                                $messages = [];
                                if (! $balanced) {
                                    $messages[] = 'Debit and credit totals must be equal.';
                                }

                                return new HtmlString(
                                    '<div class="invoice-ledger-totals">'
                                    .'<table class="w-full text-sm">'
                                    .'<tr class="'.$rowClass.'">'
                                    .'<td class="px-3 py-2 font-semibold tracking-wide">TOTAL</td>'
                                    .'<td class="w-36 px-3 py-2 text-right font-semibold tabular-nums">'.$debitLabel.'</td>'
                                    .'<td class="w-36 px-3 py-2 text-right font-semibold tabular-nums">'.$creditLabel.'</td>'
                                    .'</tr>'
                                    .'</table>'
                                    .($messages === []
                                        ? ''
                                        : '<div class="invoice-ledger-totals__msg">'.implode(' ', $messages).'</div>')
                                    .'</div>'
                                );
                            })
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ])
            ->fillForm(function (array $arguments): array {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);
                $invoice->loadMissing('financeLines');

                $lines = $invoice->financeLines
                    ->map(fn (InvoiceFinanceLine $line): array => [
                        'name' => $line->name,
                        'invoice_code_id' => $line->invoice_code_id,
                        'name_select' => $line->invoice_code_id,
                        'credit' => (float) $line->credit,
                        'debit' => (float) $line->debit,
                    ])
                    ->values()
                    ->all();

                return [
                    'contact_id' => $invoice->contact_id,
                    'project_id' => $invoice->project_id,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_date' => optional($invoice->invoice_date)?->toDateString(),
                    'vat_rate_id' => $invoice->vat_rate_id,
                    'sum_without_vat' => (float) $invoice->sum_without_vat,
                    'vat' => (float) $invoice->vat,
                    'deductible_vat' => $invoice->deductibleVatAmount(),
                    'sum_inc_vat' => (float) $invoice->sum_inc_vat,
                    'payment_term' => $invoice->payment_term,
                    'paid_amount' => (float) $invoice->paid_amount,
                    'paid' => (bool) $invoice->paid,
                    'currency' => $invoice->currencyCode(),
                    'currency_rate' => $invoice->currency_rate !== null ? (float) $invoice->currency_rate : null,
                    'sum_inc_vat_eur' => $invoice->sum_inc_vat_eur !== null ? (float) $invoice->sum_inc_vat_eur : $invoice->amountInEur(),
                    'private_provider' => (bool) $invoice->private_provider,
                    'comment' => $invoice->comment,
                    'packing_slip_code' => $invoice->packingSlipCode(),
                    'finance_type' => $invoice->financeTypeFilterValue(),
                    'lines' => $lines !== [] ? $lines : [
                        [
                            'name' => '',
                            'invoice_code_id' => null,
                            'name_select' => null,
                            'credit' => 0,
                            'debit' => 0,
                        ],
                    ],
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $invoice = $this->resolveInvoiceRecord($arguments['invoiceId'] ?? null);
                $wasDraft = $invoice->isDraft();
                $lines = array_values(array_filter(
                    $data['lines'] ?? [],
                    fn (array $line): bool => filled($line['invoice_code_id'] ?? null),
                ));

                [$creditTotal, $debitTotal, $balanced] = $this->financeLineTotals($lines);

                $category = Invoice::parseFinanceTypeFilterValue(
                    isset($data['finance_type']) && is_string($data['finance_type'])
                        ? $data['finance_type']
                        : null,
                );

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

                $published = false;

                try {
                    DB::transaction(function () use ($invoice, $lines, $data, $category, $invoiceNumber, $wasDraft, &$published): void {
                        $invoice->forceFill([
                            'contact_id' => filled($data['contact_id'] ?? null) ? (int) $data['contact_id'] : null,
                            'project_id' => filled($data['project_id'] ?? null) ? (int) $data['project_id'] : null,
                            'invoice_number' => $invoiceNumber,
                            'invoice_date' => $data['invoice_date'] ?? $invoice->invoice_date,
                            'vat_rate_id' => filled($data['vat_rate_id'] ?? null) ? (int) $data['vat_rate_id'] : null,
                            'sum_without_vat' => round((float) ($data['sum_without_vat'] ?? 0), 2),
                            'vat' => round((float) ($data['vat'] ?? 0), 2),
                            'deductible_vat' => round((float) ($data['deductible_vat'] ?? $data['vat'] ?? 0), 2),
                            'sum_inc_vat' => round((float) ($data['sum_inc_vat'] ?? 0), 2),
                            'payment_term' => Invoice::resolvePaymentTerm($data['payment_term'] ?? null),
                            'paid_amount' => round((float) ($data['paid_amount'] ?? 0), 2),
                            'paid' => (bool) ($data['paid'] ?? false),
                            'currency' => Currency::normalize(isset($data['currency']) && is_string($data['currency']) ? $data['currency'] : null),
                            'private_provider' => (bool) ($data['private_provider'] ?? false),
                            'comment' => filled($data['comment'] ?? null) ? trim((string) $data['comment']) : null,
                            'packing_slip_code' => filled($data['packing_slip_code'] ?? null)
                                ? trim((string) $data['packing_slip_code'])
                                : null,
                            'income_type_id' => $category['income_type_id'],
                            'expense_type_id' => $category['expense_type_id'],
                            'is_own_account' => $category['is_own_account'],
                        ]);

                        if ($wasDraft && $invoice->isReadyToPublish()) {
                            $invoice->is_draft = false;
                            $published = true;
                        }

                        $invoice->save();

                        if ($published && $invoice->contact_id !== null) {
                            Contact::query()->find($invoice->contact_id)?->rememberDefaultCategoryFromInvoice($invoice);
                        }

                        $invoice->financeLines()->delete();

                        foreach ($lines as $index => $line) {
                            $codeId = (int) ($line['invoice_code_id'] ?? 0);
                            $name = (string) (
                                InvoiceCode::query()->whereKey($codeId)->value('name')
                                ?? ($line['name'] ?? '')
                            );

                            $invoice->financeLines()->create([
                                'name' => $name,
                                'invoice_code_id' => $codeId,
                                'credit' => round((float) ($line['credit'] ?? 0), 2),
                                'debit' => round((float) ($line['debit'] ?? 0), 2),
                                'sort_order' => $index,
                            ]);
                        }
                    });
                } catch (UniqueConstraintViolationException) {
                    Notification::make()
                        ->title('Invoice number already exists')
                        ->danger()
                        ->send();

                    return;
                }
                $uploadedCount = 0;
                try {
                    $uploadedCount = $this->storeAdditionalDocuments(
                        $invoice,
                        $data['additional_documents'] ?? [],
                        $data['additional_document_names'] ?? [],
                    );
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title('Invoice saved, but additional documents were not uploaded')
                        ->body($exception->getMessage())
                        ->warning()
                        ->send();
                }

                $packingSlipCount = 0;
                try {
                    $packingSlipCount = $this->storePackingSlipDocuments(
                        $invoice,
                        $data['packing_slip_documents'] ?? [],
                        $data['packing_slip_document_names'] ?? [],
                    );
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title('Invoice saved, but packing slips were not uploaded')
                        ->body($exception->getMessage())
                        ->warning()
                        ->send();
                }

                $extraDocs = '';
                if ($uploadedCount > 0) {
                    $extraDocs .= ' '.$uploadedCount.' additional document(s) uploaded.';
                }
                if ($packingSlipCount > 0) {
                    $extraDocs .= ' '.$packingSlipCount.' packing slip(s) uploaded.';
                }

                if (! $balanced) {
                    Notification::make()
                        ->title($published ? 'Invoice published with warnings' : 'Invoice saved with warnings')
                        ->body(trim('Debit and credit totals are not equal.'.$extraDocs))
                        ->warning()
                        ->send();

                    return;
                }

                if ($wasDraft && ! $published) {
                    Notification::make()
                        ->title('Still a draft')
                        ->body(trim('Saved, but contact, invoice date, and amount are required before Confirm & publish.'.$extraDocs))
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($published ? 'Invoice confirmed' : 'Invoice saved')
                    ->body($uploadedCount > 0 ? $uploadedCount.' additional document(s) uploaded.' : null)
                    ->success()
                    ->send();
            });
    }

    public function updateFinanceCategory(int $invoiceId, ?string $value): void
    {
        $value = filled($value) ? trim((string) $value) : null;
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $invoice->applyFinanceCategory($value, propagateToContactSiblings: $value !== null);
    }

    #[Renderless]
    public function updateComment(int $invoiceId, ?string $value): void
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $comment = filled($value) ? trim((string) $value) : null;

        if ((string) ($invoice->comment ?? '') === (string) ($comment ?? '')) {
            return;
        }

        $invoice->forceFill([
            'comment' => $comment,
        ])->save();
    }

    #[Renderless]
    public function updatePackingSlipCode(int $invoiceId, ?string $value): void
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $code = filled($value) ? trim((string) $value) : null;

        if ((string) ($invoice->packing_slip_code ?? '') === (string) ($code ?? '')) {
            return;
        }

        $invoice->forceFill([
            'packing_slip_code' => $code,
        ])->save();
    }

    public function confirmInvoiceReview(int $invoiceId): void
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);

        if (! $invoice->isDraft()) {
            return;
        }

        $ready = $invoice->isReadyToPublish();

        $invoice->forceFill([
            'is_draft' => false,
        ])->save();

        if ($invoice->contact_id !== null) {
            Contact::query()->find($invoice->contact_id)?->rememberDefaultCategoryFromInvoice($invoice);
        }

        Notification::make()
            ->title('Review confirmed')
            ->body($ready
                ? null
                : 'OK — badge cleared. Contact, invoice date, or amount may still need attention.')
            ->{$ready ? 'success' : 'warning'}()
            ->send();
    }

    #[Renderless]
    public function updateInvoiceNumber(int $invoiceId, ?string $value): bool
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $invoiceNumber = filled($value) ? trim((string) $value) : null;

        if ((string) ($invoice->invoice_number ?? '') === (string) ($invoiceNumber ?? '')) {
            return true;
        }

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

                return false;
            }
        }

        try {
            $invoice->forceFill([
                'invoice_number' => $invoiceNumber,
            ])->save();
        } catch (UniqueConstraintViolationException) {
            Notification::make()
                ->title('Invoice number already exists')
                ->body('Choose a different invoice number.')
                ->danger()
                ->send();

            return false;
        }

        return true;
    }

    /**
     * Inline counterpart label edit (contact or sales customer company name).
     *
     * @return array{label: string}|false
     */
    #[Renderless]
    public function updateInvoiceCounterpart(int $invoiceId, ?string $value): array|false
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $invoice->loadMissing(['contact', 'order.user']);

        $name = filled($value) ? trim((string) $value) : '';
        if ($name === '') {
            Notification::make()
                ->title('Company name is required')
                ->warning()
                ->send();

            return false;
        }

        // Sales / FTE rows must show the buyer — never our own company (would display as "—").
        if ($invoice->shouldShowSalesCustomer() && $invoice->nameLooksLikeOwnCompany($name)) {
            Notification::make()
                ->title('Use the customer company, not Futura')
                ->body('Outgoing invoices show the buyer. Enter the customer name (e.g. Vinilas, UAB), not Futura Textiles Europe.')
                ->warning()
                ->send();

            return false;
        }

        if ($invoice->shouldShowSalesCustomer()) {
            $order = $invoice->order;
            $customer = $order instanceof Order ? $order->user : null;
            if ($customer instanceof User) {
                $customer->forceFill([
                    'company_name' => $name,
                ])->save();

                // Keep invoice contact aligned with the buyer when it was missing / own company.
                if ($invoice->contact_id === null || $invoice->contactIsOwnCompany()) {
                    $buyerContact = Contact::syncFromCustomer($customer);
                    if ((int) $invoice->contact_id !== (int) $buyerContact->getKey()) {
                        $invoice->forceFill(['contact_id' => $buyerContact->getKey()])->save();
                    }
                }

                return [
                    'label' => $invoice->fresh()?->loadMissing(['contact', 'order.user'])->counterpartLabel() ?? $name,
                ];
            }
        }

        $contact = $invoice->contact;

        // Missing contact, or sales row still pointing at our own company: link a (new) counterpart.
        if ($contact === null || ($invoice->shouldShowSalesCustomer() && $invoice->contactIsOwnCompany())) {
            $contact = Contact::syncFromCustomerDetails($name);
            $invoice->forceFill(['contact_id' => $contact->getKey()])->save();

            return [
                'label' => $invoice->fresh()?->loadMissing('contact')->counterpartLabel() ?? $name,
            ];
        }

        $contact->forceFill([
            'company_name' => $name,
        ])->save();

        return [
            'label' => $invoice->fresh()?->loadMissing('contact')->counterpartLabel() ?? $name,
        ];
    }

    /**
     * Inline invoice date edit. Re-renders so payment-date column stays in sync.
     */
    public function updateInvoiceDate(int $invoiceId, ?string $value): bool
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);

        if (! filled($value)) {
            Notification::make()
                ->title('Invoice date is required')
                ->warning()
                ->send();

            return false;
        }

        try {
            $date = Carbon::parse((string) $value)->toDateString();
        } catch (Throwable) {
            Notification::make()
                ->title('Invalid invoice date')
                ->warning()
                ->send();

            return false;
        }

        $invoice->forceFill([
            'invoice_date' => $date,
        ])->save();

        return true;
    }

    /**
     * Inline currency edit from invoice preview / list.
     */
    public function updateInvoiceCurrency(int $invoiceId, mixed $value): bool
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $code = Currency::normalize(is_string($value) ? $value : null);

        $invoice->forceFill([
            'currency' => $code,
        ]);
        $invoice->syncEuroConversion(refreshRate: true);
        $invoice->save();

        Notification::make()
            ->title('Currency updated')
            ->body($code)
            ->success()
            ->send();

        return true;
    }

    /**
     * Inline edit of order-line product labels shown on the invoice preview.
     * Updates catalog Product / Color / Collection (or ProductType for catalogs).
     */
    public function updateInvoiceLineField(int $invoiceId, int $productId, string $field, mixed $value): bool
    {
        if (! in_array($field, ['collection', 'color', 'product_code'], true)) {
            return false;
        }

        $invoice = $this->resolveInvoiceRecord($invoiceId);
        if ($invoice->order_id === null || $productId <= 0) {
            Notification::make()
                ->title('Line is not linked to an order product')
                ->warning()
                ->send();

            return false;
        }

        $belongsToOrder = Order::query()
            ->whereKey($invoice->order_id)
            ->whereHas('orderItems', fn ($query) => $query->where('product_id', $productId))
            ->exists();

        if (! $belongsToOrder) {
            Notification::make()
                ->title('Product is not on this invoice order')
                ->warning()
                ->send();

            return false;
        }

        $product = Product::query()
            ->with(['color.collection', 'productType'])
            ->find($productId);

        if ($product === null) {
            Notification::make()
                ->title('Product not found')
                ->warning()
                ->send();

            return false;
        }

        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            Notification::make()
                ->title('Value is required')
                ->warning()
                ->send();

            return false;
        }

        if ($field === 'product_code') {
            if (filled($product->alternative_code)) {
                $product->forceFill(['alternative_code' => $text])->save();
            } else {
                $product->forceFill(['product_code' => $text])->save();
            }
        } elseif ($product->isCatalog()) {
            if ($field === 'collection') {
                $type = $product->productType;
                if ($type === null) {
                    Notification::make()->title('Catalog type missing')->warning()->send();

                    return false;
                }
                $type->forceFill(['name' => $text])->save();
            } else {
                $product->forceFill(['name' => $text])->save();
            }
        } elseif ($field === 'collection') {
            $collection = $product->color?->collection;
            if ($collection === null) {
                Notification::make()->title('Collection missing')->warning()->send();

                return false;
            }
            $collection->forceFill(['name' => $text])->save();
        } else {
            $color = $product->color;
            if ($color === null) {
                Notification::make()->title('Color missing')->warning()->send();

                return false;
            }
            $color->forceFill(['color_name' => $text])->save();
        }

        try {
            OrderInvoiceCreator::syncAmountsAndPdf($invoice->fresh(['order.user']) ?? $invoice);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Line updated, but SharePoint PDF was not regenerated')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return true;
        }

        Notification::make()
            ->title('Line updated')
            ->body('Sales invoice PDF regenerated on SharePoint.')
            ->success()
            ->send();

        return true;
    }

    /**
     * Inline PVM classificator change for one invoice. Keeps net, recalculates VAT/total.
     *
     * @return array{
     *     vat_rate_id: ?int,
     *     vat_classificator: string,
     *     sum_without_vat: float,
     *     sum_inc_vat: float,
     *     vat: float,
     *     unusual_lt_vat: bool,
     *     unusual_lt_vat_message: ?string
     * }|false
     */
    public function updateInvoiceVatRate(int $invoiceId, mixed $value): array|false
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $vatRateId = filled($value) ? (int) $value : null;
        $vatRate = $vatRateId !== null ? VatRate::query()->find($vatRateId) : null;

        if ($vatRateId !== null && $vatRate === null) {
            Notification::make()
                ->title('Unknown PVM classificator')
                ->warning()
                ->send();

            return false;
        }

        $net = round((float) ($invoice->sum_without_vat ?? 0), 2);
        [, $vat, $sumInc] = VatRateResolver::calculateFromNet($net, $vatRate);

        $invoice->forceFill([
            'vat_rate_id' => $vatRate?->getKey(),
            'sum_without_vat' => $net,
            'vat' => (float) $vat,
            'deductible_vat' => (float) $vat,
            'sum_inc_vat' => (float) $sumInc,
            'paid' => Invoice::amountsAreFullyPaid($invoice->paid_amount, $sumInc),
        ]);
        $invoice->syncEuroConversion(refreshRate: false);
        $invoice->save();

        $invoice->refresh()->loadMissing(['contact', 'vatRate']);

        Notification::make()
            ->title('PVM classificator updated')
            ->body($vatRate !== null
                ? VatRateResolver::optionLabel($vatRate)
                : 'Cleared for this invoice.')
            ->success()
            ->send();

        $savedRate = $invoice->vatRate;

        return [
            'vat_rate_id' => $invoice->vat_rate_id !== null ? (int) $invoice->vat_rate_id : null,
            'vat_classificator' => $savedRate instanceof VatRate
                ? (string) $savedRate->classificator
                : '—',
            'sum_without_vat' => round((float) $invoice->sum_without_vat, 2),
            'sum_inc_vat' => round((float) $invoice->sum_inc_vat, 2),
            'vat' => round((float) $invoice->vat, 2),
            'unusual_lt_vat' => $invoice->hasUnusualLithuaniaVatRate(),
            'unusual_lt_vat_message' => $invoice->hasUnusualLithuaniaVatRate()
                ? $invoice->unusualLithuaniaVatWarningMessage()
                : null,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function vatRateSelectOptions(): array
    {
        return VatRate::query()
            ->orderBy('classificator')
            ->get()
            ->mapWithKeys(fn (VatRate $rate): array => [
                (int) $rate->getKey() => VatRateResolver::optionLabel($rate),
            ])
            ->all();
    }

    /**
     * Inline edit for sum_without_vat, sum_inc_vat, or vat. Recalculates related amounts and EUR conversion.
     *
     * @return array{
     *     sum_without_vat: float,
     *     sum_inc_vat: float,
     *     vat: float,
     *     sum_inc_vat_eur: ?float,
     *     unusual_lt_vat: bool,
     *     unusual_lt_vat_message: ?string
     * }|false
     */
    public function updateInvoiceSum(int $invoiceId, string $field, mixed $value): array|false
    {
        if (! in_array($field, ['sum_without_vat', 'sum_inc_vat', 'vat'], true)) {
            return false;
        }

        $invoice = $this->resolveInvoiceRecord($invoiceId);

        if ($value === null || $value === '') {
            Notification::make()
                ->title('Amount is required')
                ->warning()
                ->send();

            return false;
        }

        $raw = is_string($value)
            ? str_replace([' ', ','], ['', '.'], trim($value))
            : $value;

        if (! is_numeric($raw)) {
            Notification::make()
                ->title('Invalid amount')
                ->warning()
                ->send();

            return false;
        }

        $amount = round((float) $raw, 2);
        if ($amount < 0) {
            Notification::make()
                ->title('Amount cannot be negative')
                ->warning()
                ->send();

            return false;
        }

        $sumWithout = round((float) ($invoice->sum_without_vat ?? 0), 2);
        $sumInc = round((float) ($invoice->sum_inc_vat ?? 0), 2);

        if ($field === 'sum_without_vat') {
            $sumWithout = $amount;
            $vat = round($sumInc - $sumWithout, 2);
        } elseif ($field === 'sum_inc_vat') {
            $sumInc = $amount;
            $vat = round($sumInc - $sumWithout, 2);
        } else {
            $vat = $amount;
            $sumInc = round($sumWithout + $vat, 2);
        }

        $invoice->forceFill([
            'sum_without_vat' => $sumWithout,
            'sum_inc_vat' => $sumInc,
            'vat' => $vat,
            // Model saving hook syncs deductible when vat is dirty and deductible is not.
            'paid' => Invoice::amountsAreFullyPaid($invoice->paid_amount, $sumInc),
        ]);
        $invoice->syncEuroConversion(refreshRate: false);
        $invoice->save();

        $invoice->refresh()->loadMissing('contact');

        return [
            'sum_without_vat' => round((float) $invoice->sum_without_vat, 2),
            'sum_inc_vat' => round((float) $invoice->sum_inc_vat, 2),
            'vat' => round((float) $invoice->vat, 2),
            'sum_inc_vat_eur' => $invoice->isEuroCurrency()
                ? null
                : ($invoice->sum_inc_vat_eur !== null ? round((float) $invoice->sum_inc_vat_eur, 2) : null),
            'unusual_lt_vat' => $invoice->hasUnusualLithuaniaVatRate(),
            'unusual_lt_vat_message' => $invoice->hasUnusualLithuaniaVatRate()
                ? $invoice->unusualLithuaniaVatWarningMessage()
                : null,
        ];
    }

    /**
     * Inline payment-term edit: updates this invoice and the supplier contact default.
     *
     * @return array{payment_term: int, days_until_due: ?int, due_date: ?string, contact_updated: bool}|false
     */
    #[Renderless]
    public function updateInvoicePaymentTerm(int $invoiceId, mixed $value): array|false
    {
        $invoice = $this->resolveInvoiceRecord($invoiceId);
        $invoice->loadMissing('contact');

        if ($value === null || $value === '') {
            $term = Invoice::DEFAULT_PAYMENT_TERM_DAYS;
        } elseif (! is_numeric($value)) {
            Notification::make()
                ->title('Payment term must be a number of days')
                ->warning()
                ->send();

            return false;
        } else {
            $term = max(0, (int) $value);
        }

        $invoice->forceFill([
            'payment_term' => $term,
        ])->save();

        $contactUpdated = false;
        $contact = $invoice->contact;
        if ($contact !== null && (int) ($contact->payment_term ?? -1) !== $term) {
            $contact->forceFill([
                'payment_term' => $term,
            ])->save();
            $contactUpdated = true;
        }

        $invoice->refresh();

        return [
            'payment_term' => $invoice->effectivePaymentTermDays(),
            'days_until_due' => $invoice->daysUntilDue(),
            'due_date' => optional($invoice->dueDate())?->format('Y-m-d'),
            'contact_updated' => $contactUpdated,
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function financeCategorySelectOptions(): array
    {
        return Invoice::financeCategorySelectOptions();
    }

    public function mountedInvoiceTotalToPay(): float
    {
        $invoiceId = $this->mountedInvoiceId();

        if ($invoiceId === null) {
            return 0.0;
        }

        return round((float) (Invoice::query()->whereKey($invoiceId)->value('sum_inc_vat') ?? 0), 2);
    }

    private function mountedInvoiceId(): ?int
    {
        $rootArguments = $this->getMountedAction(0)?->getArguments() ?? [];
        $invoiceId = $rootArguments['invoiceId'] ?? null;

        if (is_numeric($invoiceId)) {
            return (int) $invoiceId;
        }

        foreach ($this->mountedActions ?? [] as $mounted) {
            $invoiceId = $mounted['arguments']['invoiceId'] ?? null;

            if (is_numeric($invoiceId)) {
                return (int) $invoiceId;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function invoiceListEagerLoads(): array
    {
        $with = [
            'contact',
            'order.user',
            'vatRate',
            'incomeType',
            'expenseType',
            'financeLines',
            'bankStatementTransactions',
            'bankStatementTransactionLinks',
        ];

        if (DbSchema::hasTable('invoice_offset_links')) {
            $with[] = 'salesOffsetLinks.purchaseInvoice';
            $with[] = 'purchaseOffsetLinks.salesInvoice';
        }

        return $with;
    }

    private function softDeleteInvoice(int $invoiceId): void
    {
        $invoice = Invoice::query()
            ->with($this->invoiceListEagerLoads())
            ->find($invoiceId);

        if ($invoice === null) {
            Notification::make()
                ->title('Invoice not found')
                ->warning()
                ->send();

            return;
        }

        $transactionIds = $invoice->bankStatementTransactions
            ->pluck('id')
            ->merge($invoice->bankStatementTransactionLinks->pluck('id'))
            ->unique()
            ->values();

        foreach ($transactionIds as $transactionId) {
            $transaction = BankStatementTransaction::query()
                ->with('invoices')
                ->find((int) $transactionId);

            if ($transaction === null) {
                continue;
            }

            BankStatementInvoiceMatcher::unlinkInvoice($transaction, $invoice);
        }

        $invoice->delete();

        Notification::make()
            ->title('Invoice deleted')
            ->success()
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    public function invoiceDetailsHeaderData(): array
    {
        $invoice = $this->resolveInvoiceRecord($this->mountedInvoiceId());
        $invoice->loadMissing([
            'contact',
            'vatRate',
            'order.user',
            'order.orderItems.product.color.collection',
            'order.package',
        ]);

        $data = InvoicePdfGenerator::buildInvoiceData($invoice);
        $lines = collect($data['lines'] ?? [])
            ->map(function (array $line) use ($invoice): array {
                $productId = (int) ($line['product_id'] ?? 0);
                $line['editable'] = $invoice->order_id !== null && $productId > 0;
                $line['edit_collection'] = (string) ($line['collection'] ?? '');
                $line['edit_product_code'] = (string) ($line['product_code'] ?? '');

                if ($productId > 0) {
                    $product = Product::query()
                        ->with(['color', 'productType'])
                        ->find($productId);
                    if ($product === null) {
                        $line['edit_color'] = (string) ($line['color'] ?? '');
                    } elseif ($product->isCatalog()) {
                        $line['edit_color'] = (string) ($product->name ?? '');
                    } elseif ($product->color !== null) {
                        $line['edit_color'] = (string) $product->color->color_name;
                    } else {
                        $line['edit_color'] = '';
                    }
                } else {
                    $line['edit_color'] = (string) ($line['color'] ?? '');
                }

                return $line;
            })
            ->all();

        $order = $invoice->order instanceof Order ? $invoice->order : null;
        $orderNumber = $data['orderNumber'] ?? null;
        if ($orderNumber === null && $order !== null) {
            $orderNumber = (int) $order->getKey();
        }

        $customerOrderNumber = $data['customerOrderNumber'] ?? null;
        if ($customerOrderNumber === null && $order !== null && filled($order->customer_order_number)) {
            $customerOrderNumber = trim((string) $order->customer_order_number);
        }

        return [
            'editable' => true,
            'invoiceId' => (int) $invoice->getKey(),
            'issuer' => $data['issuer'],
            'customer' => $data['customer'],
            'invoiceNumber' => $data['invoiceNumber'],
            'invoiceDate' => $data['invoiceDate'],
            'orderNumber' => $orderNumber,
            'customerOrderNumber' => $customerOrderNumber,
            'lines' => $lines,
            'subtotal' => $data['subtotal'],
            'shipping' => $data['shipping'],
            'sumWithoutVat' => $data['sumWithoutVat'],
            'vat' => $data['vat'],
            'sumIncVat' => $data['sumIncVat'],
            // Order totals/line editor only when the linked order has real line items.
            'hasOrderTotals' => $order !== null
                && $order->relationLoaded('orderItems')
                && $order->orderItems->isNotEmpty(),
            'currency' => $invoice->currencyCode(),
            'currencyOptions' => Currency::selectOptions($invoice->currencyCode()),
            'fileUrl' => $invoice->primarySharepointUrl(),
            'ltFileUrl' => null,
            'enFileUrl' => null,
            'orderEditUrl' => $order !== null
                ? OrderResource::getUrl('edit', ['record' => $order->getKey()])
                : null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array{0: float, 1: float, 2: bool}
     */
    private function financeLineTotals(array $lines): array
    {
        $creditTotal = 0.0;
        $debitTotal = 0.0;

        foreach ($lines as $line) {
            $creditTotal += (float) ($line['credit'] ?? 0);
            $debitTotal += (float) ($line['debit'] ?? 0);
        }

        $creditTotal = round($creditTotal, 2);
        $debitTotal = round($debitTotal, 2);

        return [$creditTotal, $debitTotal, abs($creditTotal - $debitTotal) < 0.005];
    }

    /**
     * @return array<int, string>
     */
    private function invoiceCodeOptionsByCode(?string $search = null): array
    {
        return $this->invoiceCodeQuery($search)
            ->pluck('code', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function invoiceCodeOptionsByName(?string $search = null): array
    {
        return $this->invoiceCodeQuery($search)
            ->pluck('name', 'id')
            ->all();
    }

    private function invoiceCodeQuery(?string $search = null)
    {
        return InvoiceCode::query()
            ->when(filled($search), function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('code', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('code')
            ->limit(filled($search) ? 50 : 1000);
    }

    private function syncInvoiceCodeSelections(?int $state, Set $set): void
    {
        $set('invoice_code_id', $state);
        $set('name_select', $state);

        if ($state === null) {
            $set('name', '');

            return;
        }

        $set('name', (string) (InvoiceCode::query()->whereKey($state)->value('name') ?? ''));
    }

    private function resolveInvoiceRecord(mixed $invoiceId): Invoice
    {
        if (! is_numeric($invoiceId)) {
            throw new \RuntimeException('Invoice not found.');
        }

        $invoice = Invoice::query()->find((int) $invoiceId);

        if ($invoice === null) {
            throw new \RuntimeException('Invoice not found.');
        }

        return $invoice;
    }

    private function resolveInvoiceForEmail(mixed $invoiceId): Invoice
    {
        if (! is_numeric($invoiceId)) {
            throw new \RuntimeException('Invoice not found.');
        }

        $invoice = Invoice::query()
            ->with(['order.user', 'contact'])
            ->find((int) $invoiceId);

        if ($invoice === null) {
            throw new \RuntimeException('Invoice not found.');
        }

        return $invoice;
    }

    private function additionalDocumentsListHtml(Invoice $invoice): HtmlString
    {
        return $this->invoiceAttachmentListHtml(
            $invoice->additionalDocuments(),
            $invoice,
            'No additional documents yet.',
        );
    }

    private function packingSlipDocumentsListHtml(Invoice $invoice): HtmlString
    {
        return $this->invoiceAttachmentListHtml(
            $invoice->packingSlipDocuments(),
            $invoice,
            'No packing slips yet.',
        );
    }

    /**
     * @param  list<array{name: string, path: string, item_id: ?string, web_url: ?string, original_name?: string, uploaded_at?: string}>  $files
     */
    private function invoiceAttachmentListHtml(array $files, Invoice $invoice, string $emptyMessage): HtmlString
    {
        if ($files === []) {
            return new HtmlString('<span class="text-sm text-gray-500">'.e($emptyMessage).'</span>');
        }

        $items = [];
        foreach ($files as $file) {
            $name = e($invoice->additionalDocumentLabel($file));
            $url = $invoice->additionalDocumentUrl($file);
            $items[] = $url !== null
                ? '<li><a href="'.e($url).'" target="_blank" rel="noopener" class="text-primary-600 hover:underline dark:text-primary-400">'.$name.'</a></li>'
                : '<li>'.$name.'</li>';
        }

        return new HtmlString(
            '<ul class="list-disc space-y-1 ps-5 text-sm text-gray-700 dark:text-gray-200">'.implode('', $items).'</ul>'
        );
    }

    public function getInvoices(): Collection
    {
        $cacheKey = $this->invoicesListCacheKeyFor();

        if ($this->invoicesListCache !== null && $this->invoicesListCacheKey === $cacheKey) {
            return $this->invoicesListCache;
        }

        $this->invoicesListCache = $this->computeInvoices();
        $this->invoicesListCacheKey = $cacheKey;

        return $this->invoicesListCache;
    }

    private function invoicesListCacheKeyFor(): string
    {
        return md5(json_encode([
            $this->filters,
            $this->rowLimit,
            $this->sortColumn,
            $this->sortDirection,
            $this->includePaymentSuggestions,
        ], JSON_THROW_ON_ERROR));
    }

    private function computeInvoices(): Collection
    {
        $query = Invoice::query()
            ->with($this->invoiceListEagerLoads());

        $filters = $this->filters ?? [];

        $monthKey = $this->selectedMonthKey();
        if ($monthKey !== null) {
            $bounds = ReportDateRange::boundsForMonthKey($monthKey);
            $query->where(function ($builder) use ($bounds): void {
                $builder
                    ->where(function ($dated) use ($bounds): void {
                        $dated
                            ->whereDate('invoice_date', '>=', $bounds['from'])
                            ->whereDate('invoice_date', '<=', $bounds['until']);
                    })
                    ->orWhere(function ($uploaded) use ($bounds): void {
                        // Drafts (and incomplete OCR) often have an older invoice_date —
                        // still show them in the month they were uploaded.
                        if (! $this->invoicesHaveDraftColumn()) {
                            return;
                        }

                        $uploaded
                            ->where('is_draft', true)
                            ->whereDate('upload_date', '>=', $bounds['from'])
                            ->whereDate('upload_date', '<=', $bounds['until']);
                    });
            });
        }

        $draftStatus = $filters['draft_status'] ?? null;
        if (
            $this->invoicesHaveDraftColumn()
            && ($draftStatus === 'draft' || $draftStatus === 'published')
        ) {
            $query->where('is_draft', $draftStatus === 'draft');
        }

        $invoiceSearch = trim((string) ($filters['invoice_number'] ?? ''));
        if ($invoiceSearch !== '') {
            $like = '%'.$invoiceSearch.'%';
            $query->where(function ($builder) use ($invoiceSearch, $like): void {
                $builder->where('invoice_number', 'like', $like);

                $idCandidate = ltrim($invoiceSearch, '#');
                if ($idCandidate !== '' && ctype_digit($idCandidate)) {
                    $builder
                        ->orWhere('id', (int) $idCandidate)
                        ->orWhereRaw('CAST(id AS CHAR) like ?', ['%'.$idCandidate.'%']);
                } elseif (preg_match('/\d+/', $invoiceSearch) === 1) {
                    $builder->orWhereRaw('CAST(id AS CHAR) like ?', [$like]);
                }
            });
        }

        if (filled($filters['contact_id'] ?? null)) {
            $query->where('contact_id', $filters['contact_id']);
        }

        if (filled($filters['customer_country'] ?? null)) {
            $country = trim((string) $filters['customer_country']);
            $query->where(function ($builder) use ($country): void {
                $builder
                    ->whereHas('contact', function ($contact) use ($country): void {
                        $contact->whereRaw('LOWER(TRIM(company_country)) = ?', [mb_strtolower($country)]);
                    })
                    ->orWhereHas('order.user', function ($user) use ($country): void {
                        $user->whereRaw('LOWER(TRIM(company_country)) = ?', [mb_strtolower($country)]);
                    });
            });
        }

        $customerMarket = $filters['customer_market'] ?? null;
        if ($customerMarket === 'lithuania' || $customerMarket === 'export') {
            $this->applyInvoiceCustomerMarketFilter($query, $customerMarket);
        }

        $financeKind = $filters['finance_kind'] ?? null;
        $financeType = $filters['finance_type'] ?? null;

        if (filled($financeType) && is_string($financeType)) {
            if ($financeType === Invoice::OWN_ACCOUNT_FILTER) {
                $query->where('is_own_account', true);
            } elseif (str_starts_with($financeType, 'income:')) {
                $query->where('income_type_id', (int) substr($financeType, strlen('income:')))
                    ->where('is_own_account', false);
            } elseif (str_starts_with($financeType, 'expense:')) {
                $query->where('expense_type_id', (int) substr($financeType, strlen('expense:')))
                    ->where('is_own_account', false);
            }
        } elseif ($financeKind === 'income') {
            $query->whereNotNull('income_type_id')->where('is_own_account', false);
        } elseif ($financeKind === 'expense') {
            $query->whereNotNull('expense_type_id')->where('is_own_account', false);
        } elseif ($financeKind === Invoice::OWN_ACCOUNT_FILTER) {
            $query->where('is_own_account', true);
        } elseif ($financeKind === 'missing') {
            $query
                ->where('is_own_account', false)
                ->whereNull('gl_generated_type')
                ->whereNull('income_type_id')
                ->whereNull('expense_type_id');
        }

        if (filled($filters['private_provider'] ?? null)) {
            $query->where('private_provider', (bool) (int) $filters['private_provider']);
        }

        if (filled($filters['payment_status'] ?? null)) {
            $status = $filters['payment_status'];

            $fullyPaid = function ($builder): void {
                $builder
                    ->where('paid', true)
                    ->orWhereRaw('COALESCE(sum_inc_vat, 0) > 0.004 AND ABS(COALESCE(paid_amount, 0) - sum_inc_vat) < 0.005');
            };

            if ($status === 'paid') {
                $query->where(function ($builder) use ($fullyPaid): void {
                    $fullyPaid($builder);
                });
            } elseif ($status === 'partly_paid') {
                $query
                    ->whereRaw('COALESCE(paid_amount, 0) > 0.004')
                    ->where(function ($builder) use ($fullyPaid): void {
                        $builder->whereNot(fn ($inner) => $fullyPaid($inner));
                    });
            } elseif ($status === 'unpaid') {
                $query
                    ->whereRaw('COALESCE(paid_amount, 0) <= 0.004')
                    ->where(function ($builder) use ($fullyPaid): void {
                        $builder->whereNot(fn ($inner) => $fullyPaid($inner));
                    });
            } elseif ($status === 'suggested') {
                $query->where(function ($builder) use ($fullyPaid): void {
                    $builder->whereNot(fn ($inner) => $fullyPaid($inner));
                });
            }
        }

        $commentFilter = $filters['comment'] ?? null;
        if ($commentFilter === 'with') {
            $query->whereNotNull('comment')->where('comment', '!=', '');
        } elseif ($commentFilter === 'without') {
            $query->where(function ($builder): void {
                $builder
                    ->whereNull('comment')
                    ->orWhere('comment', '');
            });
        }

        $packingSlipFilter = $filters['packing_slip'] ?? null;
        if ($packingSlipFilter === 'with') {
            $query->whereNotNull('packing_slip_documents')
                ->whereJsonLength('packing_slip_documents', '>', 0);
        } elseif ($packingSlipFilter === 'without') {
            $query->where(function ($builder): void {
                $builder
                    ->whereNull('packing_slip_documents')
                    ->orWhereJsonLength('packing_slip_documents', 0);
            });
        }
        // missing / attached / not_required applied after hydrate (sales heuristics).

        $packingSlipCodeSearch = trim((string) ($filters['packing_slip_code'] ?? ''));
        if ($packingSlipCodeSearch !== '') {
            $query->where('packing_slip_code', 'like', '%'.$packingSlipCodeSearch.'%');
        }

        // Count before joins/limit so the UI can warn when the list is truncated.
        $this->filteredRowCount = (int) (clone $query)->toBase()->getCountForPagination();

        $this->applyInvoiceSorting($query);

        $limit = max(50, min(500, (int) $this->rowLimit));
        if ($monthKey === null) {
            // All months: keep the newest slice only — full hydrate 504s behind Cloudflare.
            $limit = min($limit, 150);
        }

        $invoices = $query->limit($limit)->get();

        $wantsSuggestions = $this->includePaymentSuggestions
            || ($filters['payment_status'] ?? null) === 'suggested';

        if ($wantsSuggestions) {
            $this->attachSuggestedBankPayments($invoices);
        } else {
            // Default browsing must not run BankStatementInvoiceMatcher::suggestFor.
            foreach ($invoices as $invoice) {
                $invoice->setRelation('suggestedBankPayment', null);
            }
        }

        if (($filters['payment_status'] ?? null) === 'suggested') {
            $invoices = $invoices
                ->filter(fn ($invoice): bool => $invoice instanceof Invoice
                    && $invoice->relationLoaded('suggestedBankPayment')
                    && $invoice->getRelation('suggestedBankPayment') !== null)
                ->values();
        }

        $cmrFilter = $filters['cmr'] ?? null;
        if ($cmrFilter === 'missing') {
            $invoices = $invoices
                ->filter(fn (Invoice $invoice): bool => $invoice->isMissingCmrDocument())
                ->values();
        } elseif ($cmrFilter === 'attached') {
            $invoices = $invoices
                ->filter(fn (Invoice $invoice): bool => $invoice->requiresCmrDocument() && $invoice->hasAdditionalDocuments())
                ->values();
        } elseif ($cmrFilter === 'history') {
            $invoices = $invoices
                ->filter(fn (Invoice $invoice): bool => $invoice->isHistoricalRecord())
                ->values();
        } elseif ($cmrFilter === 'not_required') {
            $invoices = $invoices
                ->filter(fn (Invoice $invoice): bool => ! $invoice->isHistoricalRecord() && ! $invoice->requiresCmrDocument())
                ->values();
        }

        $packingSlipFilter = $filters['packing_slip'] ?? null;
        if ($packingSlipFilter === 'missing') {
            $invoices = $invoices
                ->filter(fn (Invoice $invoice): bool => $invoice->isMissingPackingSlipDocument())
                ->values();
        } elseif ($packingSlipFilter === 'attached') {
            $invoices = $invoices
                ->filter(fn (Invoice $invoice): bool => $invoice->requiresPackingSlipDocument() && $invoice->hasPackingSlipDocuments())
                ->values();
        } elseif ($packingSlipFilter === 'not_required') {
            $invoices = $invoices
                ->filter(fn (Invoice $invoice): bool => ! $invoice->requiresPackingSlipDocument())
                ->values();
        }

        return $invoices;
    }

    public function sortBy(string $column): void
    {
        if (! in_array($column, $this->sortableInvoiceColumns(), true)) {
            return;
        }

        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';

            return;
        }

        $this->sortColumn = $column;
        $this->sortDirection = in_array($column, [
            'invoice_date',
            'sum_without_vat',
            'vat',
            'sum_inc_vat',
            'paid_amount',
            'upload_date',
        ], true) ? 'desc' : 'asc';
    }

    public function isSortedBy(string $column): bool
    {
        return $this->sortColumn === $column;
    }

    public function sortDirectionFor(string $column): ?string
    {
        return $this->isSortedBy($column) ? $this->sortDirection : null;
    }

    /**
     * @return list<string>
     */
    private function sortableInvoiceColumns(): array
    {
        return [
            'buyer',
            'invoice_number',
            'invoice_date',
            'sum_without_vat',
            'vat',
            'sum_inc_vat',
            'paid_amount',
            'paid',
            'private_provider',
            'category',
            'upload_date',
        ];
    }

    /**
     * @param  Builder<Invoice>  $query
     */
    private function applyInvoiceSorting($query): void
    {
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';
        $column = in_array($this->sortColumn, $this->sortableInvoiceColumns(), true)
            ? $this->sortColumn
            : 'upload_date';

        match ($column) {
            'buyer' => $query
                ->leftJoin('contacts', 'contacts.id', '=', 'invoices.contact_id')
                ->leftJoin('orders', 'orders.id', '=', 'invoices.order_id')
                ->leftJoin('users', 'users.id', '=', 'orders.user_id')
                ->orderByRaw(
                    "CASE
                        WHEN LOWER(COALESCE(contacts.company_name, '')) LIKE '%futura textiles%'
                            THEN LOWER(COALESCE(NULLIF(TRIM(users.company_name), ''), NULLIF(TRIM(users.name), ''), 'zzz'))
                        ELSE LOWER(COALESCE(contacts.company_name, 'zzz'))
                    END ".$direction
                )
                ->orderBy('invoices.id', 'desc')
                ->select('invoices.*'),
            'invoice_number' => $query
                ->orderBy('invoices.invoice_number', $direction)
                ->orderBy('invoices.id', 'desc'),
            'invoice_date' => $query
                ->orderBy('invoices.invoice_date', $direction)
                ->orderBy('invoices.id', 'desc'),
            'sum_without_vat' => $query
                ->orderBy('invoices.sum_without_vat', $direction)
                ->orderBy('invoices.id', 'desc'),
            'vat' => $query
                ->orderBy('invoices.vat', $direction)
                ->orderBy('invoices.id', 'desc'),
            'sum_inc_vat' => $query
                ->orderBy('invoices.sum_inc_vat', $direction)
                ->orderBy('invoices.id', 'desc'),
            'paid_amount' => $query
                ->orderBy('invoices.paid_amount', $direction)
                ->orderBy('invoices.id', 'desc'),
            'paid' => $query
                ->orderBy('invoices.paid', $direction)
                ->orderBy('invoices.paid_amount', $direction)
                ->orderBy('invoices.id', 'desc'),
            'private_provider' => $query
                ->orderBy('invoices.private_provider', $direction)
                ->orderBy('invoices.id', 'desc'),
            'category' => $query
                ->leftJoin('income_types', 'income_types.id', '=', 'invoices.income_type_id')
                ->leftJoin('expense_types', 'expense_types.id', '=', 'invoices.expense_type_id')
                ->orderByRaw(
                    'CASE
                        WHEN invoices.is_own_account = 1 THEN 3
                        WHEN invoices.income_type_id IS NOT NULL THEN 1
                        WHEN invoices.expense_type_id IS NOT NULL THEN 2
                        ELSE 0
                    END '.$direction
                )
                ->orderByRaw('COALESCE(income_types.name, expense_types.name) '.$direction)
                ->orderBy('invoices.id', 'desc')
                ->select('invoices.*'),
            default => $query
                ->orderBy('invoices.upload_date', $direction)
                ->orderBy('invoices.id', 'desc'),
        };
    }

    /**
     * @return array{
     *     count: int,
     *     sum_without_vat: float,
     *     vat: float,
     *     sum_inc_vat: float,
     *     paid_amount: float,
     *     outstanding: float,
     *     income_sum: float,
     *     expense_sum: float
     * }
     */
    public function summary(): array
    {
        $invoices = $this->getInvoices();

        $sumWithoutVat = 0.0;
        $vat = 0.0;
        $sumIncVat = 0.0;
        $paidAmount = 0.0;
        $outstanding = 0.0;
        $incomeSum = 0.0;
        $expenseSum = 0.0;
        $missingCmr = 0;

        foreach ($invoices as $invoice) {
            $amount = (float) $invoice->sum_without_vat;
            $sumWithoutVat += $amount;
            $vat += (float) $invoice->vat;
            $sumIncVat += (float) $invoice->sum_inc_vat;
            $paidAmount += (float) ($invoice->paid_amount ?? 0);
            $outstanding += $invoice->outstandingAmount();

            if ($invoice->isMissingCmrDocument()) {
                $missingCmr++;
            }

            match ($invoice->financeCategoryKind()) {
                'income' => $incomeSum += $amount,
                'expense' => $invoice->isSupplierCreditNote()
                    ? $incomeSum += $amount
                    : $expenseSum += $amount,
                default => null,
            };
        }

        return [
            'count' => $invoices->count(),
            'sum_without_vat' => round($sumWithoutVat, 2),
            'vat' => round($vat, 2),
            'sum_inc_vat' => round($sumIncVat, 2),
            'paid_amount' => round($paidAmount, 2),
            'outstanding' => round($outstanding, 2),
            'income_sum' => round($incomeSum, 2),
            'expense_sum' => round($expenseSum, 2),
            'missing_cmr' => $missingCmr,
        ];
    }

    /**
     * @return list<int>
     */
    public function listedInvoiceIds(): array
    {
        return array_map(
            intval(...),
            $this->getInvoices()->modelKeys(),
        );
    }

    public function toggleSelectAllInvoices(): void
    {
        $listedIds = $this->listedInvoiceIds();

        if ($listedIds === []) {
            $this->selectAllInvoices = false;
            $this->selectedInvoiceIds = [];
            $this->paymentAmounts = [];

            return;
        }

        $selected = collect($this->selectedInvoiceIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($selected === collect($listedIds)->sort()->values()->all()) {
            $this->selectAllInvoices = false;
            $this->selectedInvoiceIds = [];
            $this->paymentAmounts = [];

            return;
        }

        $this->selectedInvoiceIds = array_map(
            static fn (int $id): string => (string) $id,
            $listedIds,
        );
        $this->selectAllInvoices = true;
        $this->syncPaymentAmountsForSelection();
    }

    public function updatedSelectAllInvoices(mixed $value): void
    {
        if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            $this->selectedInvoiceIds = array_map(
                static fn (int $id): string => (string) $id,
                $this->listedInvoiceIds(),
            );
            $this->syncPaymentAmountsForSelection();

            return;
        }

        $this->selectedInvoiceIds = [];
        $this->paymentAmounts = [];
    }

    public function updatedSelectedInvoiceIds(): void
    {
        $listedIds = $this->listedInvoiceIds();
        $listedLookup = array_flip($listedIds);

        $this->selectedInvoiceIds = collect($this->selectedInvoiceIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => isset($listedLookup[$id]))
            ->unique()
            ->values()
            ->map(fn (int $id): string => (string) $id)
            ->all();

        $this->selectAllInvoices = $listedIds !== []
            && count($this->selectedInvoiceIds) === count($listedIds);

        $this->syncPaymentAmountsForSelection();
    }

    private function syncPaymentAmountsForSelection(): void
    {
        $selectedIds = collect($this->selectedInvoiceIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $this->paymentAmounts = collect($this->paymentAmounts)
            ->filter(fn ($amount, $key): bool => in_array((int) $key, $selectedIds, true))
            ->all();

        if ($selectedIds === []) {
            return;
        }

        $outstandingById = Invoice::query()
            ->whereIn('id', $selectedIds)
            ->get()
            ->filter(fn (Invoice $invoice): bool => OpenInvoicesReportBuilder::isPayableInvoice($invoice))
            ->mapWithKeys(fn (Invoice $invoice): array => [
                (string) $invoice->getKey() => $invoice->outstandingAmount(),
            ]);

        foreach ($selectedIds as $id) {
            $key = (string) $id;
            $outstanding = round((float) ($outstandingById[$key] ?? 0), 2);
            if ($outstanding <= 0) {
                unset($this->paymentAmounts[$key]);

                continue;
            }

            if (! array_key_exists($key, $this->paymentAmounts)
                || $this->paymentAmounts[$key] === null
                || $this->paymentAmounts[$key] === '') {
                $this->paymentAmounts[$key] = $outstanding;
            }
        }
    }

    public function updatedFilters(): void
    {
        $paymentStatus = $this->filters['payment_status'] ?? null;
        if ($paymentStatus !== 'suggested') {
            $this->includePaymentSuggestions = false;
        }

        $this->forgetInvoicesListCache();
        $this->updatedSelectedInvoiceIds();
    }

    public function refreshList(): void
    {
        $this->forgetInvoicesListCache();
        // Re-render with current filters (Livewire round-trip reloads query results).
    }

    public function resetFilters(): void
    {
        $filters = ['month' => $this->invoiceMonthKeysWithData()[0] ?? 'last'];

        $this->filters = $filters;
        $this->filtersForm->fill($filters);
        $this->selectedInvoiceIds = [];
        $this->paymentAmounts = [];
        $this->selectAllInvoices = false;
        $this->includePaymentSuggestions = false;
        $this->forgetInvoicesListCache();
        $this->sortColumn = 'upload_date';
        $this->sortDirection = 'desc';
    }

    public function showAllMonths(): void
    {
        $this->filters = array_merge($this->filters ?? [], ['month' => 'any']);
        $this->filtersForm->fill($this->filters);
        $this->includePaymentSuggestions = false;
        $this->forgetInvoicesListCache();
        $this->sortColumn = 'upload_date';
        $this->sortDirection = 'desc';
    }

    private function forgetInvoicesListCache(): void
    {
        $this->invoicesListCache = null;
        $this->invoicesListCacheKey = null;
    }

    public function isInvoiceListTruncated(): bool
    {
        $limit = max(50, min(500, (int) $this->rowLimit));
        if ($this->selectedMonthKey() === null) {
            $limit = min($limit, 150);
        }

        return $this->filteredRowCount > $limit;
    }

    public function invoiceListCap(): int
    {
        $limit = max(50, min(500, (int) $this->rowLimit));

        return $this->selectedMonthKey() === null ? min($limit, 150) : $limit;
    }

    private function invoicesHaveDraftColumn(): bool
    {
        static $hasColumn = null;

        return $hasColumn ??= DbSchema::hasColumn('invoices', 'is_draft');
    }

    public function hasActiveInvoiceFilters(): bool
    {
        $month = trim((string) (($this->filters ?? [])['month'] ?? ''));

        return $this->hasNonMonthInvoiceFilters()
            || ($month !== '' && $month !== 'any');
    }

    /**
     * Non-month filters widen search across all months when Month is left blank.
     */
    private function hasNonMonthInvoiceFilters(): bool
    {
        $filters = $this->filters ?? [];

        return filled($filters['invoice_number'] ?? null)
            || filled($filters['contact_id'] ?? null)
            || filled($filters['customer_country'] ?? null)
            || filled($filters['customer_market'] ?? null)
            || filled($filters['finance_kind'] ?? null)
            || filled($filters['finance_type'] ?? null)
            || filled($filters['draft_status'] ?? null)
            || filled($filters['private_provider'] ?? null)
            || filled($filters['payment_status'] ?? null)
            || filled($filters['comment'] ?? null)
            || filled($filters['cmr'] ?? null)
            || filled($filters['packing_slip'] ?? null)
            || filled($filters['packing_slip_code'] ?? null);
    }

    /**
     * @param  Builder<Invoice>  $query
     */
    private function applyInvoiceCustomerMarketFilter($query, string $market): void
    {
        $isExport = $market === 'export';

        $query->where(function ($builder) use ($isExport): void {
            $builder
                ->whereHas(
                    'order.user',
                    fn ($user) => $isExport ? $user->exportMarket() : $user->lithuaniaMarket(),
                )
                ->orWhere(function ($withoutOrderUser) use ($isExport): void {
                    $withoutOrderUser
                        ->whereDoesntHave('order.user')
                        ->whereHas(
                            'contact',
                            fn ($contact) => $isExport ? $contact->exportMarket() : $contact->lithuaniaMarket(),
                        );
                });
        });
    }

    /**
     * @param  Collection<int, Invoice>  $invoices
     */
    private function attachSuggestedBankPayments(Collection $invoices): void
    {
        foreach ($invoices as $invoice) {
            $invoice->setRelation('suggestedBankPayment', null);
        }

        $unpaid = $invoices
            ->filter(fn (Invoice $invoice): bool => ! $invoice->isFullyPaid() && $invoice->invoice_date !== null)
            ->values();

        if ($unpaid->isEmpty()) {
            return;
        }

        /** @var Carbon $earliest */
        $earliest = $unpaid->min('invoice_date');
        /** @var Carbon $latest */
        $latest = $unpaid->max('invoice_date');

        $from = $earliest->copy()->subDays(BankStatementInvoiceMatcher::DATE_WINDOW_AFTER_DAYS);
        $until = $latest->copy()->addDays(BankStatementInvoiceMatcher::DATE_WINDOW_BEFORE_DAYS);

        $transactions = BankStatementTransaction::query()
            ->withoutLinkedDocument()
            ->where('no_document_needed', false)
            ->where('is_historical', false)
            ->whereDoesntHave('invoices')
            ->whereBetween('booking_date', [$from->toDateString(), $until->toDateString()])
            ->orderByDesc('booking_date')
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        if ($transactions->isEmpty()) {
            return;
        }

        $suggestions = BankStatementInvoiceMatcher::suggestFor($transactions);
        if ($suggestions->isEmpty()) {
            return;
        }

        $unpaidById = $unpaid->keyBy(fn (Invoice $invoice): int => (int) $invoice->getKey());
        $assignedInvoiceIds = [];

        foreach ($suggestions as $transactionId => $suggestedInvoice) {
            $invoiceId = (int) $suggestedInvoice->getKey();
            if (isset($assignedInvoiceIds[$invoiceId]) || ! $unpaidById->has($invoiceId)) {
                continue;
            }

            $transaction = $transactions->firstWhere('id', (int) $transactionId);
            if ($transaction === null) {
                continue;
            }

            $unpaidById->get($invoiceId)?->setRelation('suggestedBankPayment', $transaction);
            $assignedInvoiceIds[$invoiceId] = true;
        }
    }

    /**
     * @return array<string, string>
     */
    private function monthFilterOptions(): array
    {
        $thisKey = now()->format('Y-m');
        $lastKey = $this->defaultMonthKey();

        $options = [
            'any' => 'All months',
            'this' => 'This month',
            'last' => 'Last month',
        ];

        foreach ($this->invoiceMonthKeysWithData() as $key) {
            $key = (string) $key;
            if ($key === $thisKey || $key === $lastKey) {
                continue;
            }
            $options[$key] = $this->monthTitle($key);
        }

        return $options;
    }

    /**
     * Months that actually have invoice activity (skips one-off OCR/wrong dates).
     *
     * @return list<string>
     */
    private function invoiceMonthKeysWithData(): array
    {
        $connection = Invoice::query()->getConnection();
        $monthExpression = $connection->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', invoice_date)"
            : "DATE_FORMAT(invoice_date, '%Y-%m')";

        $counts = Invoice::query()
            ->whereNotNull('invoice_date')
            ->selectRaw("{$monthExpression} as month_key, COUNT(*) as invoice_count")
            ->groupBy('month_key')
            ->orderByDesc('month_key')
            ->pluck('invoice_count', 'month_key')
            ->filter(fn ($count, $key): bool => is_string($key) && preg_match('/^\d{4}-\d{2}$/', $key) === 1)
            ->all();

        $bankMonths = BankStatementTransaction::query()
            ->whereNotNull('month_key')
            ->where('month_key', '!=', '')
            ->distinct()
            ->pluck('month_key')
            ->filter(fn ($key): bool => is_string($key) && preg_match('/^\d{4}-\d{2}$/', $key) === 1)
            ->all();

        $keys = [];
        foreach ($counts as $key => $count) {
            // Keep months with real volume, or any month that also has bank statements.
            if ((int) $count >= 2 || in_array($key, $bankMonths, true)) {
                $keys[] = (string) $key;
            }
        }

        if ($keys === []) {
            $keys = array_keys($counts);
        }

        if ($keys === []) {
            $keys = [$this->defaultMonthKey()];
        }

        rsort($keys);

        return array_values($keys);
    }

    public function defaultMonthKey(): string
    {
        return now()->subMonthNoOverflow()->format('Y-m');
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

        $available = $this->invoiceMonthKeysWithData();

        if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            if ($available === [] || in_array($month, $available, true)) {
                return $month;
            }
        }

        // Soft default: last month while the month field is empty and no other filters are set.
        if ($this->filtersWidenBeyondMonth()) {
            return null;
        }

        return $this->defaultMonthKey();
    }

    /**
     * Any non-month filter skips the soft month default (search across all months).
     */
    private function filtersWidenBeyondMonth(): bool
    {
        return $this->hasNonMonthInvoiceFilters();
    }

    public function selectedMonthLabel(): ?string
    {
        $key = $this->selectedMonthKey();
        if ($key === null) {
            return null;
        }

        return $this->monthTitle($key);
    }

    public function isUsingSoftMonthDefault(): bool
    {
        return blank($this->filters['month'] ?? null) && ! $this->filtersWidenBeyondMonth();
    }

    public function monthTitle(string $monthKey): string
    {
        try {
            return Carbon::createFromFormat('Y-m', $monthKey)->format('Y-m');
        } catch (Throwable) {
            return $monthKey;
        }
    }
}
