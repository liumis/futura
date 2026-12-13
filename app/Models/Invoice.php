<?php

namespace App\Models;

use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Support\ReportListLinks;
use App\Services\InvoiceDefaultFinanceLines;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class Invoice extends Model
{
    use SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (Invoice $invoice): void {
            // Default deductible VAT = VAT; keep in sync when VAT changes unless deductible was edited in the same save.
            if ($invoice->isDirty('vat') && ! $invoice->isDirty('deductible_vat')) {
                $invoice->deductible_vat = round((float) ($invoice->vat ?? 0), 2);
            }

            if ($invoice->deductible_vat === null && $invoice->vat !== null) {
                $invoice->deductible_vat = round((float) $invoice->vat, 2);
            }
        });
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'contact_id',
        'project_id',
        'order_id',
        'invoice_series_id',
        'series_number',
        'invoice_number',
        'invoice_date',
        'sum_without_vat',
        'vat',
        'deductible_vat',
        'sum_inc_vat',
        'currency',
        'currency_rate',
        'sum_inc_vat_eur',
        'payment_term',
        'paid_amount',
        'paid',
        'private_provider',
        'comment',
        'is_history',
        'is_draft',
        'income_type_id',
        'expense_type_id',
        'is_own_account',
        'gl_generated_type',
        'gl_generated_key',
        'vat_rate_id',
        'upload_date',
        'uploaded_by',
        'pdf_path',
        'file_content',
        'file_name',
        'file_mime',
        'sharepoint_web_url',
        'sharepoint_item_id',
        'sharepoint_path',
        'sharepoint_files',
        'additional_documents',
        'packing_slip_documents',
        'packing_slip_code',
        'sales_lines',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'sum_without_vat' => 'decimal:2',
            'vat' => 'decimal:2',
            'deductible_vat' => 'decimal:2',
            'sum_inc_vat' => 'decimal:2',
            'currency_rate' => 'decimal:6',
            'sum_inc_vat_eur' => 'decimal:2',
            'payment_term' => 'integer',
            'paid_amount' => 'decimal:2',
            'paid' => 'boolean',
            'private_provider' => 'boolean',
            'is_own_account' => 'boolean',
            'is_history' => 'boolean',
            'is_draft' => 'boolean',
            'upload_date' => 'date',
            'additional_documents' => 'array',
            'packing_slip_documents' => 'array',
            'sales_lines' => 'array',
            'sharepoint_files' => 'array',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Deductible / atskaitomas PVM for FR0600 field 25. Defaults to invoice VAT.
     */
    public function deductibleVatAmount(): float
    {
        if ($this->deductible_vat !== null) {
            return round((float) $this->deductible_vat, 2);
        }

        return round((float) ($this->vat ?? 0), 2);
    }

    public function currencyCode(): string
    {
        return Currency::normalize($this->currency);
    }

    public function isEuroCurrency(): bool
    {
        return $this->currencyCode() === 'EUR';
    }

    /**
     * Snapshot FX conversion from the currencies list (foreign units per 1 EUR).
     */
    public function syncEuroConversion(bool $refreshRate = true): void
    {
        $code = $this->currencyCode();
        $original = round((float) ($this->sum_inc_vat ?? 0), 2);

        if ($code === 'EUR') {
            $this->currency_rate = 1;
            $this->sum_inc_vat_eur = $original;

            return;
        }

        $rate = $refreshRate || $this->currency_rate === null || (float) $this->currency_rate <= 0
            ? Currency::rateFor($code)
            : (float) $this->currency_rate;

        if ($rate === null || $rate <= 0) {
            return;
        }

        $this->currency_rate = $rate;
        $this->sum_inc_vat_eur = Currency::toEur($original, $code, $rate);
    }

    public function amountInEur(): float
    {
        if ($this->isEuroCurrency()) {
            return round((float) ($this->sum_inc_vat ?? 0), 2);
        }

        if ($this->sum_inc_vat_eur !== null) {
            return round((float) $this->sum_inc_vat_eur, 2);
        }

        return Currency::toEur((float) ($this->sum_inc_vat ?? 0), $this->currencyCode()) ?? 0.0;
    }

    public function outstandingAmountInEur(): float
    {
        if ($this->isEuroCurrency()) {
            return $this->outstandingAmount();
        }

        $total = round((float) ($this->sum_inc_vat ?? 0), 2);
        if (abs($total) < 0.005) {
            return 0.0;
        }

        $ratio = $this->outstandingAmount() / abs($total);

        return round(abs($this->amountInEur()) * $ratio, 2);
    }

    /**
     * Amount in the invoice currency that corresponds to a bank payment.
     */
    public function amountFromBankPayment(float $bankAmount, ?string $bankCurrency = 'EUR'): float
    {
        $bankAmount = round($bankAmount, 2);
        $bankCurrency = Currency::normalize($bankCurrency);
        $invoiceCurrency = $this->currencyCode();

        if ($bankCurrency === $invoiceCurrency) {
            return $bankAmount;
        }

        // Prefer settling the remaining original balance when the bank amount matches EUR total/outstanding.
        if ($bankCurrency === 'EUR') {
            if (abs($bankAmount - $this->outstandingAmountInEur()) < 0.02
                || abs($bankAmount - abs($this->amountInEur())) < 0.02) {
                return $this->outstandingAmount();
            }

            $converted = Currency::fromEur(
                $bankAmount,
                $invoiceCurrency,
                $this->currency_rate !== null ? (float) $this->currency_rate : null,
            );

            return $converted ?? 0.0;
        }

        $eur = Currency::toEur($bankAmount, $bankCurrency);
        if ($eur === null) {
            return 0.0;
        }

        if ($invoiceCurrency === 'EUR') {
            return $eur;
        }

        return Currency::fromEur(
            $eur,
            $invoiceCurrency,
            $this->currency_rate !== null ? (float) $this->currency_rate : null,
        ) ?? 0.0;
    }

    public function comparableAmountForBank(?string $bankCurrency = 'EUR'): float
    {
        return Currency::normalize($bankCurrency) === 'EUR'
            ? $this->amountInEur()
            : round((float) ($this->sum_inc_vat ?? 0), 2);
    }

    public function comparableOutstandingForBank(?string $bankCurrency = 'EUR'): float
    {
        return Currency::normalize($bankCurrency) === 'EUR'
            ? $this->outstandingAmountInEur()
            : $this->outstandingAmount();
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Display name for the Counterpart column.
     * Income/sales invoices must show the customer — never our own company.
     */
    public function counterpartLabel(): string
    {
        $this->loadMissing(['contact', 'order.user', 'bankStatementTransactions', 'bankStatementTransactionLinks']);

        if ($this->shouldShowSalesCustomer()) {
            $customer = $this->resolvedSalesCustomerName();
            if ($customer !== null) {
                return $customer;
            }

            // Own company as contact with no customer resolved — do not show Futura.
            if ($this->contactIsOwnCompany()) {
                return '—';
            }
        }

        return trim((string) ($this->contact?->company_name ?? '')) ?: '—';
    }

    /**
     * Income (or FTE sales) rows should prefer the customer over the issuer contact.
     */
    public function shouldShowSalesCustomer(): bool
    {
        if ($this->is_own_account) {
            return false;
        }

        if ($this->income_type_id && ! $this->expense_type_id) {
            return true;
        }

        return $this->looksLikeSalesInvoice();
    }

    public function resolvedSalesCustomerName(): ?string
    {
        $this->loadMissing(['order.user', 'bankStatementTransactions', 'bankStatementTransactionLinks']);

        $customer = $this->order?->user;
        if ($customer !== null) {
            $name = trim((string) ($customer->company_name ?: $customer->name));
            if ($name !== '' && ! $this->nameLooksLikeOwnCompany($name)) {
                return $name;
            }
        }

        if ($this->contact !== null && ! $this->contactIsOwnCompany()) {
            $name = trim((string) ($this->contact->company_name ?? ''));
            if ($name !== '') {
                return $name;
            }
        }

        // Bank payers are not the sales customer — never use them for FTE / order invoices
        // (e.g. Uogos paying a Futura→Futura sales invoice must not rename the counterpart).
        if ($this->looksLikeSalesInvoice() || filled($this->order_id)) {
            return null;
        }

        foreach ($this->bankPaymentCounterparts() as $name) {
            if ($name !== '' && ! $this->nameLooksLikeOwnCompany($name)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function bankPaymentCounterparts(): array
    {
        $this->loadMissing(['bankStatementTransactions', 'bankStatementTransactionLinks']);

        return $this->bankStatementTransactions
            ->merge($this->bankStatementTransactionLinks)
            ->sortByDesc(fn (BankStatementTransaction $tx): string => (string) ($tx->booking_date?->toDateString() ?? ''))
            ->map(function (BankStatementTransaction $tx): string {
                $name = trim((string) ($tx->counterpart_name ?? ''));
                if ($name === '') {
                    return '';
                }

                $upper = mb_strtoupper($name);
                if (str_starts_with($upper, 'DU ')
                    || str_contains($upper, 'VALSTYBIN')
                    || str_contains($upper, 'VMI')
                    || str_contains($upper, 'SODRA')
                    || str_contains($upper, 'MUITIN')) {
                    return '';
                }

                return $name;
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function contactIsOwnCompany(): bool
    {
        if (! $this->contact_id) {
            return false;
        }

        static $issuerId = null;
        if ($issuerId === null) {
            try {
                $issuerId = (int) CompanySetting::instance()->syncContact()->getKey();
            } catch (\Throwable) {
                $issuerId = 0;
            }
        }

        if ($issuerId > 0 && (int) $this->contact_id === $issuerId) {
            return true;
        }

        return $this->nameLooksLikeOwnCompany((string) ($this->contact?->company_name ?? ''));
    }

    public function nameLooksLikeOwnCompany(string $name): bool
    {
        $name = mb_strtolower(trim($name));

        return $name !== '' && str_contains($name, 'futura textiles');
    }

    /**
     * Point sales invoices at the customer contact (not our own company).
     */
    public function syncSalesCounterpartFromOrder(): bool
    {
        return $this->syncSalesCounterpart();
    }

    /**
     * Point income/sales invoices at the customer contact (order user or bank payer).
     */
    public function syncSalesCounterpart(): bool
    {
        if (! $this->shouldShowSalesCustomer() || ! $this->contactIsOwnCompany()) {
            return false;
        }

        $this->loadMissing(['order.user', 'bankStatementTransactions', 'bankStatementTransactionLinks']);

        $buyer = null;
        $customer = $this->order?->user;
        if ($customer !== null) {
            $buyer = Contact::syncFromCustomer($customer);
        }

        if ($buyer === null) {
            $name = $this->bankPaymentCounterparts()[0] ?? null;
            if (filled($name)) {
                $buyer = Contact::syncFromCustomerDetails($name);
            }
        }

        if ($buyer === null || (int) $this->contact_id === (int) $buyer->getKey()) {
            return false;
        }

        $this->forceFill(['contact_id' => $buyer->getKey()])->save();

        return true;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function invoiceSeries(): BelongsTo
    {
        return $this->belongsTo(InvoiceSeries::class);
    }

    public function uploadedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function incomeType(): BelongsTo
    {
        return $this->belongsTo(IncomeType::class);
    }

    public function expenseType(): BelongsTo
    {
        return $this->belongsTo(ExpenseType::class);
    }

    public const OWN_ACCOUNT_FILTER = 'own_account';

    public const OWN_ACCOUNT_LABEL = 'Savo sąskaita';

    /** Supplier credit note — list amounts use + (not −). */
    public const CREDIT_NOTE_EXPENSE_TYPE = 'Kreditinė sąskaita';

    /** Default days until payment is due when none is set on the invoice or customer. */
    public const DEFAULT_PAYMENT_TERM_DAYS = 30;

    /**
     * @return 'income'|'expense'|'own_account'|null
     */
    public function financeCategoryKind(): ?string
    {
        if ($this->is_own_account) {
            return self::OWN_ACCOUNT_FILTER;
        }

        if ($this->income_type_id) {
            return 'income';
        }

        if ($this->expense_type_id) {
            return 'expense';
        }

        return null;
    }

    /**
     * Sign used for invoice list amounts (+ income / − expense).
     * Supplier credit notes (Kreditinė sąskaita) display as + even though they
     * stay under Expense categories for filtering.
     * Missing type defaults to expense (company-account outcome) unless bank
     * links clearly show incoming money.
     *
     * @return 'income'|'expense'|null
     */
    public function displayAmountKind(): ?string
    {
        if ($this->isSupplierCreditNote()) {
            return 'income';
        }

        $kind = $this->financeCategoryKind();

        if ($kind === 'income' || $kind === 'expense') {
            return $kind;
        }

        if ($kind === self::OWN_ACCOUNT_FILTER) {
            return null;
        }

        $fromBank = $this->inferredAmountKindFromBankLinks();
        if ($fromBank !== null) {
            return $fromBank;
        }

        // Uncategorised invoices are treated as outcomes from company accounts.
        return 'expense';
    }

    public function isSupplierCreditNote(): bool
    {
        $this->loadMissing('expenseType');

        return $this->expense_type_id !== null
            && $this->expenseType?->name === self::CREDIT_NOTE_EXPENSE_TYPE;
    }

    public static function creditNoteExpenseTypeId(): ?int
    {
        $id = ExpenseType::query()->where('name', self::CREDIT_NOTE_EXPENSE_TYPE)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * @return 'income'|'expense'|null
     */
    public function inferredAmountKindFromBankLinks(): ?string
    {
        $links = $this->linkedBankStatementTransactions()
            ->reject(fn (BankStatementTransaction $row): bool => $row->isInternalTransfer());

        if ($links->isEmpty()) {
            return null;
        }

        $hasIncome = $links->contains(
            fn (BankStatementTransaction $row): bool => (bool) $row->direction?->isIncome(),
        );
        $hasOutcome = $links->contains(
            fn (BankStatementTransaction $row): bool => $row->direction !== null && ! $row->direction->isIncome(),
        );

        if ($hasOutcome && ! $hasIncome) {
            return 'expense';
        }

        if ($hasIncome && ! $hasOutcome) {
            return 'income';
        }

        return null;
    }

    public function financeCategoryName(): ?string
    {
        $this->loadMissing(['incomeType', 'expenseType']);

        return match ($this->financeCategoryKind()) {
            'income' => $this->incomeType?->name,
            'expense' => $this->expenseType?->name,
            self::OWN_ACCOUNT_FILTER => self::OWN_ACCOUNT_LABEL,
            default => null,
        };
    }

    public static function goodsIncomeTypeId(): ?int
    {
        $id = IncomeType::query()->where('name', 'Prekės')->value('id');

        return $id !== null ? (int) $id : null;
    }

    public static function servicesIncomeTypeId(): ?int
    {
        $id = IncomeType::query()->where('name', 'Paslaugos')->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Manual / service invoice line items for generated sales PDFs.
     *
     * @return list<array{description: string, quantity: float, unit_price: float, line_total: float}>
     */
    public function salesLines(): array
    {
        if (! is_array($this->sales_lines)) {
            return [];
        }

        $lines = [];
        foreach ($this->sales_lines as $row) {
            if (! is_array($row)) {
                continue;
            }

            $description = trim((string) ($row['description'] ?? ''));
            if ($description === '') {
                continue;
            }

            $quantity = round((float) ($row['quantity'] ?? 0), 3);
            $unitPrice = round((float) ($row['unit_price'] ?? 0), 2);
            $lineTotal = array_key_exists('line_total', $row)
                ? round((float) $row['line_total'], 2)
                : round($quantity * $unitPrice, 2);

            $lines[] = [
                'description' => $description,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        return $lines;
    }

    public function hasManualSalesLines(): bool
    {
        return $this->salesLines() !== [];
    }

    public function isServiceSalesInvoice(): bool
    {
        $servicesId = self::servicesIncomeTypeId();

        return $servicesId !== null && (int) $this->income_type_id === $servicesId;
    }

    public static function goodsExpenseTypeId(): ?int
    {
        $id = ExpenseType::query()->where('name', 'Prekės')->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function looksLikeSalesInvoice(): bool
    {
        if ($this->order_id) {
            return true;
        }

        $number = strtoupper(trim((string) ($this->invoice_number ?? '')));

        return $number !== '' && str_starts_with($number, 'FTE');
    }

    public function looksLikeOwnAccountTransfer(): bool
    {
        $hay = mb_strtolower(trim((string) ($this->invoice_number ?? '')));

        if ($hay === '') {
            return false;
        }

        return str_contains($hay, 'tarp savo')
            || str_contains($hay, 'between account')
            || str_contains($hay, 'savo sąskaita')
            || str_contains($hay, 'savo saskaita');
    }

    /**
     * Prefill missing category from provider default, then known sales / own-account heuristics.
     */
    public function applySuggestedCategoryIfMissing(): bool
    {
        if ($this->is_own_account || $this->income_type_id || $this->expense_type_id) {
            return false;
        }

        if ($this->looksLikeOwnAccountTransfer()) {
            $this->forceFill([
                'is_own_account' => true,
                'income_type_id' => null,
                'expense_type_id' => null,
            ])->save();

            return true;
        }

        $this->loadMissing('contact');
        $providerDefault = $this->contact?->defaultFinanceTypeValue();
        if ($providerDefault !== null) {
            $parsed = self::parseFinanceTypeFilterValue($providerDefault);
            $this->forceFill($parsed)->save();

            return true;
        }

        if (! $this->looksLikeSalesInvoice()) {
            return false;
        }

        $incomeTypeId = self::goodsIncomeTypeId();
        if ($incomeTypeId === null) {
            return false;
        }

        $this->forceFill([
            'income_type_id' => $incomeTypeId,
            'expense_type_id' => null,
            'is_own_account' => false,
        ])->save();

        return true;
    }

    /**
     * Stored category only (no sales / own-account suggestions).
     *
     * @return 'income:123'|'expense:123'|'own_account'|null
     */
    public function storedFinanceTypeValue(): ?string
    {
        if ($this->is_own_account) {
            return self::OWN_ACCOUNT_FILTER;
        }

        if ($this->income_type_id) {
            return 'income:'.$this->income_type_id;
        }

        if ($this->expense_type_id) {
            return 'expense:'.$this->expense_type_id;
        }

        return null;
    }

    /**
     * @return 'income:123'|'expense:123'|'own_account'|null
     */
    public function financeTypeFilterValue(): ?string
    {
        $stored = $this->storedFinanceTypeValue();
        if ($stored !== null) {
            return $stored;
        }

        if ($this->looksLikeOwnAccountTransfer()) {
            return self::OWN_ACCOUNT_FILTER;
        }

        if ($this->looksLikeSalesInvoice()) {
            $incomeTypeId = self::goodsIncomeTypeId();

            return $incomeTypeId !== null ? 'income:'.$incomeTypeId : null;
        }

        return null;
    }

    /**
     * @return array{income_type_id: int|null, expense_type_id: int|null, is_own_account: bool}
     */
    public static function parseFinanceTypeFilterValue(?string $value): array
    {
        if ($value === self::OWN_ACCOUNT_FILTER) {
            return [
                'income_type_id' => null,
                'expense_type_id' => null,
                'is_own_account' => true,
            ];
        }

        if (! filled($value) || ! is_string($value)) {
            return [
                'income_type_id' => null,
                'expense_type_id' => null,
                'is_own_account' => false,
            ];
        }

        if (str_starts_with($value, 'income:')) {
            return [
                'income_type_id' => (int) substr($value, strlen('income:')),
                'expense_type_id' => null,
                'is_own_account' => false,
            ];
        }

        if (str_starts_with($value, 'expense:')) {
            return [
                'income_type_id' => null,
                'expense_type_id' => (int) substr($value, strlen('expense:')),
                'is_own_account' => false,
            ];
        }

        return [
            'income_type_id' => null,
            'expense_type_id' => null,
            'is_own_account' => false,
        ];
    }

    public static function isValidFinanceCategoryValue(?string $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        if ($value === self::OWN_ACCOUNT_FILTER) {
            return true;
        }

        if (str_starts_with($value, 'income:')) {
            $id = (int) substr($value, strlen('income:'));

            return $id > 0 && IncomeType::query()->whereKey($id)->exists();
        }

        if (str_starts_with($value, 'expense:')) {
            $id = (int) substr($value, strlen('expense:'));

            return $id > 0 && ExpenseType::query()->whereKey($id)->exists();
        }

        return false;
    }

    public function applyFinanceCategory(?string $value, bool $propagateToContactSiblings = false): bool
    {
        $value = filled($value) ? trim((string) $value) : null;

        if (! self::isValidFinanceCategoryValue($value)) {
            return false;
        }

        $category = self::parseFinanceTypeFilterValue($value);

        $unchanged = (int) ($this->income_type_id ?? 0) === (int) ($category['income_type_id'] ?? 0)
            && (int) ($this->expense_type_id ?? 0) === (int) ($category['expense_type_id'] ?? 0)
            && (bool) $this->is_own_account === $category['is_own_account'];

        if (! $unchanged) {
            $this->forceFill($category)->save();
        }

        $this->loadMissing('contact');
        $fresh = $this->fresh() ?? $this;
        $this->contact?->rememberDefaultCategoryFromInvoice($fresh);

        if ($value !== null && ! $fresh->is_own_account) {
            InvoiceDefaultFinanceLines::apply($fresh);
        }

        if ($propagateToContactSiblings && $value !== null && $this->contact) {
            $this->contact->applyFinanceCategoryToUncategorizedInvoices(
                $value,
                exceptInvoiceId: (int) $this->getKey(),
            );
        }

        return ! $unchanged;
    }

    /**
     * Fill uncategorized invoices using each contact's default or a stored sibling category.
     *
     * @return array{contacts: int, invoices: int}
     */
    public static function fillMissingCategoriesFromContactHistory(): array
    {
        $contactIds = static::query()
            ->whereNull('gl_generated_type')
            ->where(fn ($q) => $q->where('is_own_account', false)->orWhereNull('is_own_account'))
            ->whereNull('income_type_id')
            ->whereNull('expense_type_id')
            ->whereNotNull('contact_id')
            ->distinct()
            ->pluck('contact_id');

        $contactsUpdated = 0;
        $invoicesUpdated = 0;

        Contact::query()
            ->whereIn('id', $contactIds)
            ->orderBy('id')
            ->each(function (Contact $contact) use (&$contactsUpdated, &$invoicesUpdated): void {
                $value = $contact->inferredFinanceCategoryValue();
                if ($value === null) {
                    return;
                }

                $updated = $contact->applyFinanceCategoryToUncategorizedInvoices($value);
                if ($updated > 0) {
                    $contactsUpdated++;
                    $invoicesUpdated += $updated;
                }
            });

        return [
            'contacts' => $contactsUpdated,
            'invoices' => $invoicesUpdated,
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function financeCategorySelectOptions(): array
    {
        return [
            'Income' => IncomeType::query()
                ->orderBy('name')
                ->get()
                ->mapWithKeys(fn (IncomeType $type): array => ['income:'.$type->id => $type->name])
                ->all(),
            'Expense' => ExpenseType::query()
                ->orderBy('name')
                ->get()
                ->mapWithKeys(fn (ExpenseType $type): array => ['expense:'.$type->id => $type->name])
                ->all(),
            'Other' => [
                self::OWN_ACCOUNT_FILTER => self::OWN_ACCOUNT_LABEL,
            ],
        ];
    }

    public static function financeCategoryLabel(?string $value): ?string
    {
        if (! filled($value) || ! is_string($value)) {
            return null;
        }

        foreach (self::financeCategorySelectOptions() as $group) {
            if (isset($group[$value])) {
                return $group[$value];
            }
        }

        return null;
    }

    public function vatRate(): BelongsTo
    {
        return $this->belongsTo(VatRate::class);
    }

    public function financeLines(): HasMany
    {
        return $this->hasMany(InvoiceFinanceLine::class)->orderBy('sort_order')->orderBy('id');
    }

    public function bankStatementTransactions(): HasMany
    {
        return $this->hasMany(BankStatementTransaction::class);
    }

    public function bankStatementTransactionLinks(): BelongsToMany
    {
        return $this->belongsToMany(BankStatementTransaction::class, 'bank_statement_transaction_invoice')
            ->withPivot('amount')
            ->withTimestamps();
    }

    public function salesOffsetLinks(): HasMany
    {
        return $this->hasMany(InvoiceOffsetLink::class, 'sales_invoice_id');
    }

    public function purchaseOffsetLinks(): HasMany
    {
        return $this->hasMany(InvoiceOffsetLink::class, 'purchase_invoice_id');
    }

    public function hasOffsetLinks(): bool
    {
        if (! Schema::hasTable('invoice_offset_links')) {
            return false;
        }

        if ($this->relationLoaded('salesOffsetLinks') && $this->salesOffsetLinks->isNotEmpty()) {
            return true;
        }

        if ($this->relationLoaded('purchaseOffsetLinks') && $this->purchaseOffsetLinks->isNotEmpty()) {
            return true;
        }

        return $this->salesOffsetLinks()->exists() || $this->purchaseOffsetLinks()->exists();
    }

    /**
     * Offset / užskaita allocations where this invoice is the sales (debtor) side.
     */
    public function linkedOffsetAllocatedTotal(): float
    {
        if (! Schema::hasTable('invoice_offset_links')) {
            return 0.0;
        }

        if ($this->relationLoaded('salesOffsetLinks')) {
            return round((float) $this->salesOffsetLinks->sum('amount'), 2);
        }

        return round((float) $this->salesOffsetLinks()->sum('amount'), 2);
    }

    /**
     * Offset / užskaita allocations where this invoice is the purchase (creditor) side.
     */
    public function linkedPurchaseOffsetAllocatedTotal(): float
    {
        if (! Schema::hasTable('invoice_offset_links')) {
            return 0.0;
        }

        if ($this->relationLoaded('purchaseOffsetLinks')) {
            return round((float) $this->purchaseOffsetLinks->sum('amount'), 2);
        }

        return round((float) $this->purchaseOffsetLinks()->sum('amount'), 2);
    }

    /**
     * Bank statement lines linked via primary FK and/or pivot (same data as Bank Statements).
     *
     * @return \Illuminate\Support\Collection<int, BankStatementTransaction>
     */
    public function linkedBankStatementTransactions()
    {
        $this->loadMissing(['bankStatementTransactions', 'bankStatementTransactionLinks']);

        return $this->bankStatementTransactions
            ->merge($this->bankStatementTransactionLinks)
            ->unique(fn (BankStatementTransaction $row): int => (int) $row->getKey())
            ->sortByDesc(fn (BankStatementTransaction $row): string => optional($row->booking_date)->format('Y-m-d').'-'.$row->getKey())
            ->values();
    }

    public function hasSharepointLink(): bool
    {
        return filled($this->sharepoint_web_url)
            || filled($this->sharepoint_item_id)
            || $this->sharepointFiles() !== [];
    }

    public function hasStoredFile(): bool
    {
        return $this->hasSharepointLink();
    }

    public function languageSharepointWebUrl(string $lang): ?string
    {
        $file = $this->sharepointFileForLanguage($lang);

        return self::normalizeExternalSharepointUrl(
            filled($file['web_url'] ?? null) ? (string) $file['web_url'] : null,
        );
    }

    public function primarySharepointUrl(): ?string
    {
        $candidates = [];

        if (filled($this->sharepoint_web_url)) {
            $candidates[] = (string) $this->sharepoint_web_url;
        }

        foreach (['lt', 'en', 'bi'] as $lang) {
            $url = $this->languageSharepointWebUrl($lang);
            if ($url !== null) {
                $candidates[] = $url;
            }
        }

        foreach ($this->sharepointFiles() as $file) {
            if (filled($file['web_url'] ?? null)) {
                $candidates[] = (string) $file['web_url'];
            }
        }

        foreach ($candidates as $candidate) {
            $url = self::normalizeExternalSharepointUrl($candidate);
            if ($url !== null) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Accept only real SharePoint / https URLs — never localhost or app hosts.
     */
    public static function normalizeExternalSharepointUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || self::isLocalAppUrl($url)) {
            return null;
        }

        if (preg_match('#^https://#i', $url) === 1) {
            return $url;
        }

        return null;
    }

    private static function isLocalAppUrl(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: $url);
        if (str_contains($path, '/invoices/') && str_contains($path, '/file')) {
            return true;
        }

        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return false;
        }

        $appHost = strtolower((string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: ''));

        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || str_ends_with($host, '.localhost')
            || ($appHost !== '' && $host === $appHost && ! str_contains($host, 'sharepoint'));
    }

    /**
     * Public UI URL for the invoice PDF — SharePoint only.
     * Never returns /invoices/{id}/file or other app-host links.
     *
     * When $lang is set (lt/en), prefer that language’s SharePoint file, then bilingual.
     */
    public function displayFileUrl(?string $lang = null): ?string
    {
        $lang = $lang !== null ? strtolower(trim($lang)) : null;
        $wantsLanguage = $lang !== null && $lang !== '';

        if ($wantsLanguage) {
            return $this->languagePdfUrl($lang)
                ?? $this->languagePdfUrl('bi')
                ?? $this->primarySharepointUrl();
        }

        return $this->primarySharepointUrl();
    }

    /**
     * Authenticated app route that redirects to SharePoint or generates the PDF.
     * Use only for server-side generate/download flows — not for UI hrefs.
     */
    public function localFileRouteUrl(?string $lang = null): string
    {
        $params = ['invoice' => $this->getKey()];
        if (filled($lang)) {
            $params['lang'] = strtolower(trim((string) $lang));
        }

        return route('invoices.file', $params);
    }

    /**
     * SharePoint web URL for a language PDF only (no local route fallback).
     */
    public function languagePdfUrl(string $lang): ?string
    {
        return $this->languageSharepointWebUrl(strtolower(trim($lang)));
    }

    /**
     * Invoice number · SharePoint · order — number opens Invoices (edit_invoice / quick view entry).
     * Icons open SharePoint PDF and the linked order (never /invoices/{id}/file).
     */
    public function openDocumentLinksHtml(
        string $linkClass = 'text-primary-600 hover:underline dark:text-primary-400',
    ): string {
        $number = e($this->displayNumber());
        $pdfUrl = $this->primarySharepointUrl();
        $editUrl = ReportListLinks::invoiceUrl($this);
        $orderUrl = filled($this->order_id)
            ? OrderResource::getUrl('edit', ['record' => $this->order_id])
            : null;

        $parts = [
            '<a href="'.e($editUrl).'" class="'.$linkClass.'" title="Open invoice">'.$number.'</a>',
        ];

        $docIcon = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="inline-block h-3.5 w-3.5 align-text-bottom" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" /></svg>';
        $bagIcon = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="inline-block h-3.5 w-3.5 align-text-bottom" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007ZM8.625 10.5a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm7.5 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" /></svg>';

        if ($pdfUrl !== null) {
            $parts[] = '<a href="'.e($pdfUrl).'" target="_blank" rel="noopener noreferrer" class="'.$linkClass.' inline-flex items-center" title="Open invoice PDF on SharePoint" aria-label="Open on SharePoint">'.$docIcon.'</a>';
        }

        if ($orderUrl !== null) {
            $parts[] = '<a href="'.e($orderUrl).'" target="_blank" rel="noopener noreferrer" class="'.$linkClass.' inline-flex items-center" title="Open order" aria-label="Open order">'.$bagIcon.'</a>';
        }

        return '<span class="inline-flex items-center gap-1 whitespace-nowrap">'.implode(' · ', $parts).'</span>';
    }

    /**
     * @return list<array{lang?: string, name?: string, path?: string, item_id?: ?string, web_url?: ?string}>
     */
    public function sharepointFiles(): array
    {
        if (! is_array($this->sharepoint_files)) {
            return [];
        }

        return array_values(array_filter(
            $this->sharepoint_files,
            fn ($row): bool => is_array($row) && (filled($row['item_id'] ?? null) || filled($row['web_url'] ?? null)),
        ));
    }

    /**
     * @return array{lang?: string, name?: string, path?: string, item_id?: ?string, web_url?: ?string}|null
     */
    public function sharepointFileForLanguage(string $lang): ?array
    {
        $lang = strtolower(trim($lang));

        foreach ($this->sharepointFiles() as $file) {
            if (strtolower((string) ($file['lang'] ?? '')) === $lang) {
                return $file;
            }
        }

        return null;
    }

    public function hasBilingualSalesPdfs(): bool
    {
        // Legacy dual LT+EN files, or the new single bilingual PDF (`lang=bi` / primary SharePoint).
        if ($this->sharepointFileForLanguage('lt') !== null
            && $this->sharepointFileForLanguage('en') !== null) {
            return true;
        }

        return $this->sharepointFileForLanguage('bi') !== null
            || $this->hasSharepointLink();
    }

    public function canOpenLanguagePdf(): bool
    {
        if ($this->is_own_account) {
            return false;
        }

        return $this->looksLikeSalesInvoice()
            || $this->hasBilingualSalesPdfs()
            || ($this->file_mime === 'application/pdf' && ($this->order_id || $this->income_type_id));
    }

    public function displayNumber(): string
    {
        return filled($this->invoice_number) ? (string) $this->invoice_number : 'Invoice #'.$this->getKey();
    }

    public static function findByNumber(?string $number): ?self
    {
        $number = trim((string) $number);
        if ($number === '') {
            return null;
        }

        return static::query()->where('invoice_number', $number)->first();
    }

    /**
     * Payment term days used for due-date math (falls back to company default).
     */
    public function effectivePaymentTermDays(): int
    {
        if ($this->payment_term === null || $this->payment_term === '') {
            return self::DEFAULT_PAYMENT_TERM_DAYS;
        }

        return max(0, (int) $this->payment_term);
    }

    public function dueDate(): ?Carbon
    {
        if ($this->invoice_date === null) {
            return null;
        }

        return $this->invoice_date->copy()->addDays($this->effectivePaymentTermDays());
    }

    /**
     * Signed day count until due date (negative = overdue). Null when no invoice date.
     */
    public function daysUntilDue(): ?int
    {
        $due = $this->dueDate();
        if ($due === null) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays($due->copy()->startOfDay(), false);
    }

    public function outstandingAmount(): float
    {
        $total = round((float) $this->sum_inc_vat, 2);
        $paid = round((float) ($this->paid_amount ?? 0), 2);

        // Supplier credit notes keep a negative face value; outstanding is the unsettled magnitude.
        if ($total < 0) {
            return max(0, round(abs($total) - abs($paid), 2));
        }

        return max(0, round($total - $paid, 2));
    }

    public function isFullyPaid(): bool
    {
        return (bool) $this->paid || self::amountsAreFullyPaid($this->paid_amount, $this->sum_inc_vat);
    }

    public function isPartlyPaid(): bool
    {
        $paid = round((float) ($this->paid_amount ?? 0), 2);

        return $paid > 0.004 && ! $this->isFullyPaid();
    }

    /**
     * @return 'paid'|'partly_paid'|'unpaid'
     */
    public function paymentSettlementStatus(): string
    {
        if ($this->isFullyPaid()) {
            return 'paid';
        }

        if ($this->isPartlyPaid()) {
            return 'partly_paid';
        }

        return 'unpaid';
    }

    public function paymentSettlementLabel(): string
    {
        return match ($this->paymentSettlementStatus()) {
            'paid' => 'Paid',
            'partly_paid' => 'Partly paid',
            default => 'Not paid',
        };
    }

    public function markFullyPaid(): void
    {
        $total = round((float) ($this->sum_inc_vat ?? 0), 2);

        $this->forceFill([
            'paid_amount' => $total,
            'paid' => abs($total) >= 0.005,
        ]);
        $this->normalizePaymentState();
        $this->save();

        try {
            \App\Services\BankStatements\BankStatementInvoiceMatcher::linkOrphanPaidIfUnique($this->fresh() ?? $this);
        } catch (\Throwable) {
            // Marking paid must succeed even when no unique bank line exists.
        }
    }

    public function markUnpaid(): void
    {
        $this->forceFill([
            'paid_amount' => 0,
            'paid' => false,
        ]);
        $this->normalizePaymentState();
        $this->save();
    }

    public function applyBankPaymentAmount(float $amount): void
    {
        $total = round((float) $this->sum_inc_vat, 2);
        $paid = round((float) ($this->paid_amount ?? 0), 2);
        $delta = max(0, round($amount, 2));

        if ($total < 0) {
            // Credit notes: move paid_amount from 0 toward the negative total.
            $next = round($paid - $delta, 2);
            $this->forceFill([
                'paid_amount' => max($total, min(0, $next)),
                'paid' => false,
            ]);
        } else {
            $this->forceFill([
                'paid_amount' => min($total, round($paid + $delta, 2)),
                'paid' => false,
            ]);
        }

        $this->normalizePaymentState();
        $this->save();
    }

    /**
     * After a bank link, snap to fully paid when the payment covers the invoice
     * (remaining balance, EUR-comparable amount, or face-value match).
     */
    public function markPaidIfCoveredByBankPayment(float $bankPaymentAmount, ?string $bankCurrency = 'EUR'): void
    {
        $this->refresh();

        $total = round((float) ($this->sum_inc_vat ?? 0), 2);
        if (abs($total) < 0.005) {
            return;
        }

        $bankPaymentAmount = round(abs($bankPaymentAmount), 2);
        $bankCurrency = Currency::normalize($bankCurrency ?? 'EUR');

        $covered = $this->outstandingAmount() < 0.005
            || $this->comparableOutstandingForBank($bankCurrency) < 0.02
            || abs($bankPaymentAmount - abs($this->comparableAmountForBank($bankCurrency))) < 0.02
            || abs($bankPaymentAmount - abs($total)) < 0.02;

        if (! $covered) {
            return;
        }

        $this->forceFill([
            'paid_amount' => $total,
            'paid' => true,
        ])->save();
    }

    public function reverseBankPaymentAmount(float $amount): void
    {
        $total = round((float) ($this->sum_inc_vat ?? 0), 2);
        $paid = round((float) ($this->paid_amount ?? 0), 2);
        $delta = max(0, round($amount, 2));

        if ($total < 0) {
            // Credit notes: move paid_amount back toward 0.
            $next = round($paid + $delta, 2);
            $this->forceFill([
                'paid_amount' => min(0, max($total, $next)),
                'paid' => false,
            ]);
        } else {
            $this->forceFill([
                'paid_amount' => max(0, round($paid - $delta, 2)),
                'paid' => false,
            ]);
        }

        $this->normalizePaymentState();
        $this->save();
    }

    public function hasBankPaymentLinks(): bool
    {
        // Prefer already-loaded relations so bulk matchers do not fire exists() N×M times.
        if ($this->relationLoaded('bankStatementTransactionLinks')
            || $this->relationLoaded('bankStatementTransactions')) {
            $linksLoaded = $this->relationLoaded('bankStatementTransactionLinks');
            $directLoaded = $this->relationLoaded('bankStatementTransactions');

            if ($linksLoaded && $this->bankStatementTransactionLinks->isNotEmpty()) {
                return true;
            }

            if ($directLoaded && $this->bankStatementTransactions->isNotEmpty()) {
                return true;
            }

            // Both sides loaded (or the only loaded side is empty) — trust memory.
            if ($linksLoaded && $directLoaded) {
                return false;
            }

            if ($linksLoaded) {
                return $this->bankStatementTransactions()->exists();
            }

            return $this->bankStatementTransactionLinks()->exists();
        }

        return $this->bankStatementTransactionLinks()->exists()
            || $this->bankStatementTransactions()->exists();
    }

    /**
     * Sum of linked bank payment allocations in invoice currency (pivot amounts, else converted bank amount).
     */
    public function linkedBankPaymentAllocatedTotal(): float
    {
        $this->loadMissing(['bankStatementTransactionLinks', 'bankStatementTransactions']);

        $total = 0.0;
        $seen = [];

        foreach ($this->bankStatementTransactionLinks as $transaction) {
            $id = (int) $transaction->getKey();
            $seen[$id] = true;
            $pivotAmount = round((float) ($transaction->pivot->amount ?? 0), 2);
            if ($pivotAmount >= 0.005) {
                $total += $pivotAmount;
            } else {
                $total += $this->convertBankAmountToInvoiceCurrency(
                    abs((float) $transaction->amount),
                    $transaction->currency,
                );
            }
        }

        foreach ($this->bankStatementTransactions as $transaction) {
            $id = (int) $transaction->getKey();
            if (isset($seen[$id])) {
                continue;
            }

            $total += $this->convertBankAmountToInvoiceCurrency(
                abs((float) $transaction->amount),
                $transaction->currency,
            );
        }

        return round($total, 2);
    }

    /**
     * Recalculate paid / partly paid from linked bank payments + invoice offsets (does not persist).
     * Overpayment vs invoice total is reflected on the bank settlement side.
     */
    public function applyBankLinkPaymentState(): bool
    {
        $hasBank = $this->hasBankPaymentLinks();
        $hasOffset = $this->hasOffsetLinks();

        if (! $hasBank && ! $hasOffset) {
            return false;
        }

        $bankAllocated = $hasBank ? $this->linkedBankPaymentAllocatedTotal() : 0.0;
        $offsetAllocated = $this->linkedOffsetAllocatedTotal() + $this->linkedPurchaseOffsetAllocatedTotal();
        $allocated = round($bankAllocated + $offsetAllocated, 2);
        $total = round((float) ($this->sum_inc_vat ?? 0), 2);
        $absTotal = abs($total);

        if ($absTotal < 0.005) {
            $this->paid_amount = 0;
            $this->paid = false;

            return true;
        }

        if ($total < 0) {
            if ($allocated + 0.02 >= $absTotal) {
                $this->paid_amount = $total;
                $this->paid = true;
            } else {
                $this->paid_amount = round(-min($absTotal, $allocated), 2);
                $this->paid = false;
            }

            return true;
        }

        if ($allocated + 0.02 >= $total) {
            $this->paid_amount = $total;
            $this->paid = true;
        } else {
            $this->paid_amount = max(0, min($total, $allocated));
            $this->paid = false;
        }

        return true;
    }

    /**
     * Persist paid/partly-paid status from current bank payment + offset links.
     */
    public function resyncPaymentFromBankLinks(): bool
    {
        if (! $this->applyBankLinkPaymentState()) {
            return false;
        }

        $this->normalizePaymentState();
        $this->save();

        return true;
    }

    /**
     * Amount in invoice currency for a bank payment, without depending on current paid_amount.
     */
    public function convertBankAmountToInvoiceCurrency(float $bankAmount, ?string $bankCurrency = 'EUR'): float
    {
        $bankAmount = round(abs($bankAmount), 2);
        $bankCurrency = Currency::normalize($bankCurrency ?? 'EUR');
        $invoiceCurrency = $this->currencyCode();

        if ($bankCurrency === $invoiceCurrency) {
            return $bankAmount;
        }

        if ($bankCurrency === 'EUR') {
            $total = round((float) ($this->sum_inc_vat ?? 0), 2);
            $eurTotal = $this->amountInEur();
            if ($total >= 0.005 && abs($bankAmount - $eurTotal) < 0.02) {
                return $total;
            }

            return Currency::fromEur(
                $bankAmount,
                $invoiceCurrency,
                $this->currency_rate !== null ? (float) $this->currency_rate : null,
            ) ?? 0.0;
        }

        $eur = Currency::toEur($bankAmount, $bankCurrency);
        if ($eur === null) {
            return 0.0;
        }

        if ($invoiceCurrency === 'EUR') {
            return $eur;
        }

        return Currency::fromEur(
            $eur,
            $invoiceCurrency,
            $this->currency_rate !== null ? (float) $this->currency_rate : null,
        ) ?? 0.0;
    }

    public function isOverdue(mixed $asOf = null): bool
    {
        if ($this->isFullyPaid()) {
            return false;
        }

        $due = $this->dueDate();
        if ($due === null) {
            return false;
        }

        $asOfDate = $asOf instanceof Carbon
            ? $asOf->copy()->startOfDay()
            : now()->copy()->startOfDay();

        return $due->lt($asOfDate);
    }

    public static function amountsAreFullyPaid(mixed $paidAmount, mixed $total): bool
    {
        $paid = round((float) $paidAmount, 2);
        $sum = round((float) $total, 2);

        return abs($sum) >= 0.005 && abs($paid - $sum) < 0.005;
    }

    public static function paymentTermFromCustomer(?User $customer): ?int
    {
        if ($customer !== null && $customer->payment_term !== null) {
            $days = (int) $customer->payment_term;

            return $days >= 0 ? $days : self::DEFAULT_PAYMENT_TERM_DAYS;
        }

        return self::DEFAULT_PAYMENT_TERM_DAYS;
    }

    /**
     * Payment term for purchase invoices linked to a provider contact.
     */
    public static function paymentTermFromContact(?Contact $contact): int
    {
        if ($contact === null) {
            return self::DEFAULT_PAYMENT_TERM_DAYS;
        }

        return $contact->resolvedPaymentTermDays();
    }

    /**
     * Resolve payment term days from form/import input, falling back to the company default.
     */
    public static function resolvePaymentTerm(mixed $value): int
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_PAYMENT_TERM_DAYS;
        }

        return max(0, (int) $value);
    }

    public function normalizePaymentState(): void
    {
        $this->payment_term = $this->payment_term === null || $this->payment_term === ''
            ? null
            : max(0, (int) $this->payment_term);

        $total = round((float) $this->sum_inc_vat, 2);
        $paidAmount = round((float) ($this->paid_amount ?? 0), 2);

        if ((bool) $this->paid && ! self::amountsAreFullyPaid($paidAmount, $total)) {
            $paidAmount = $total;
        }

        $this->paid_amount = $paidAmount;
        $this->paid = self::amountsAreFullyPaid($paidAmount, $total);
    }

    public function fileUrl(): string
    {
        return $this->primarySharepointUrl() ?? '#';
    }

    /**
     * @return list<array{name: string, path: string, item_id: ?string, web_url: ?string, original_name?: string, uploaded_at?: string}>
     */
    public function additionalDocuments(): array
    {
        if (! is_array($this->additional_documents)) {
            return [];
        }

        return array_values(array_filter(
            $this->additional_documents,
            fn ($file): bool => is_array($file) && filled($file['path'] ?? $file['web_url'] ?? $file['name'] ?? null),
        ));
    }

    public function hasAdditionalDocuments(): bool
    {
        return $this->additionalDocuments() !== [];
    }

    /**
     * @return list<array{name: string, path: string, item_id: ?string, web_url: ?string, original_name?: string, uploaded_at?: string}>
     */
    public function packingSlipDocuments(): array
    {
        if (! is_array($this->packing_slip_documents)) {
            return [];
        }

        return array_values(array_filter(
            $this->packing_slip_documents,
            fn ($file): bool => is_array($file) && filled($file['path'] ?? $file['web_url'] ?? $file['name'] ?? null),
        ));
    }

    public function hasPackingSlipDocuments(): bool
    {
        return $this->packingSlipDocuments() !== [];
    }

    public function packingSlipCode(): ?string
    {
        $code = trim((string) ($this->packing_slip_code ?? ''));

        return $code !== '' ? $code : null;
    }

    public function hasPackingSlipCode(): bool
    {
        return $this->packingSlipCode() !== null;
    }

    /**
     * Outgoing goods sales invoices (order / FTE / Prekės income) expect a packing slip.
     */
    public function requiresPackingSlipDocument(): bool
    {
        if ($this->is_own_account || $this->expense_type_id !== null) {
            return false;
        }

        if ($this->looksLikeSalesInvoice()) {
            return true;
        }

        $goodsId = self::goodsIncomeTypeId();

        return $goodsId !== null && (int) $this->income_type_id === $goodsId;
    }

    public function isMissingPackingSlipDocument(): bool
    {
        return $this->requiresPackingSlipDocument() && ! $this->hasPackingSlipDocuments();
    }

    /**
     * Manually marked as history — documents (CMR) are not required.
     */
    public function isHistoricalRecord(): bool
    {
        return (bool) $this->is_history;
    }

    public function isDraft(): bool
    {
        return (bool) $this->is_draft;
    }

    /**
     * Draft can be published once company, date, and a total are present.
     */
    public function isReadyToPublish(): bool
    {
        if ($this->contact_id === null) {
            return false;
        }

        if ($this->invoice_date === null) {
            return false;
        }

        $total = (float) ($this->sum_inc_vat ?? 0);
        $net = (float) ($this->sum_without_vat ?? 0);

        return $total > 0.004 || $net > 0.004;
    }

    /**
     * Sales invoice to a non-LT (export) customer — CMR proof of delivery is expected.
     */
    public function isExportSale(): bool
    {
        if ($this->is_own_account || $this->income_type_id === null) {
            return false;
        }

        $this->loadMissing(['contact', 'order.user']);

        $user = $this->order?->user;
        if ($user !== null && $user->export !== null) {
            return (bool) $user->export;
        }

        return ! $this->customerIsLithuania();
    }

    public function customerIsLithuania(): bool
    {
        $this->loadMissing(['contact', 'order.user']);

        $user = $this->order?->user;
        if ($user !== null && $user->export === false) {
            return true;
        }

        $country = mb_strtolower(trim((string) (
            $this->contact?->company_country
            ?: $user?->company_country
            ?: ''
        )));

        if (in_array($country, ['lithuania', 'lietuva', 'lt'], true)) {
            return true;
        }

        $vat = strtoupper(preg_replace('/\s+/', '', (string) (
            $this->contact?->company_vat
            ?: $user?->company_vat
            ?: ''
        )) ?? '');

        return str_starts_with($vat, 'LT');
    }

    public function requiresCmrDocument(): bool
    {
        return ! $this->isHistoricalRecord() && $this->isExportSale();
    }

    public function isMissingCmrDocument(): bool
    {
        return $this->requiresCmrDocument() && ! $this->hasAdditionalDocuments();
    }

    public function additionalDocumentLabel(array $file): string
    {
        $original = trim((string) ($file['original_name'] ?? ''));
        if ($original !== '') {
            return $original;
        }

        $name = trim((string) ($file['name'] ?? ''));

        return $name !== '' ? $name : 'Document';
    }

    public function additionalDocumentUrl(array $file): ?string
    {
        $url = trim((string) ($file['web_url'] ?? ''));

        return $url !== '' ? $url : null;
    }

    /**
     * Supplier/buyer contact is Lithuanian (country or LT VAT code).
     */
    public function counterpartIsLithuania(): bool
    {
        $this->loadMissing('contact');

        $contact = $this->contact;
        if (! $contact instanceof Contact) {
            return false;
        }

        $country = mb_strtolower(trim((string) ($contact->company_country ?? '')));
        if (in_array($country, ['lithuania', 'lietuva', 'lt'], true)) {
            return true;
        }

        $vat = strtoupper(preg_replace('/\s+/', '', (string) ($contact->company_vat ?? '')) ?? '');

        return str_starts_with($vat, 'LT');
    }

    /**
     * Implied VAT % from sum_inc_vat vs sum_without_vat, or null when not computable.
     */
    public function impliedVatRatePercent(): ?float
    {
        $net = round((float) ($this->sum_without_vat ?? 0), 2);
        $gross = round((float) ($this->sum_inc_vat ?? 0), 2);

        if ($net <= 0.004) {
            return abs($gross - $net) < 0.005 ? 0.0 : null;
        }

        return round((($gross - $net) / $net) * 100, 2);
    }

    /**
     * LT counterpart with VAT rate that is neither ~0% nor ~21%.
     */
    public function hasUnusualLithuaniaVatRate(): bool
    {
        if (! $this->counterpartIsLithuania()) {
            return false;
        }

        $rate = $this->impliedVatRatePercent();
        if ($rate === null) {
            return false;
        }

        if (abs($rate) < 0.05) {
            return false;
        }

        if (abs($rate - 21.0) < 0.15) {
            return false;
        }

        return true;
    }

    public function unusualLithuaniaVatWarningMessage(): string
    {
        $rate = $this->impliedVatRatePercent();
        $label = $rate === null ? 'unknown' : rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.').'%';

        return 'Lithuania supplier/buyer: VAT rate looks like '.$label.' (expected 0% or 21%).';
    }

    /**
     * Linked bank payment does not involve any My Company (Futura) bank account.
     */
    public function hasForeignAccountWarning(): bool
    {
        return $this->foreignAccountWarningMessage() !== null;
    }

    public function foreignAccountWarningMessage(): ?string
    {
        foreach ($this->linkedBankStatementTransactions() as $transaction) {
            if (! $transaction instanceof BankStatementTransaction) {
                continue;
            }

            $message = $transaction->foreignAccountWarningMessage();
            if ($message !== null) {
                return $message;
            }
        }

        return null;
    }

    /** @deprecated Use hasForeignAccountWarning() */
    public function hasRelatedCompanyAccountWarning(): bool
    {
        return $this->hasForeignAccountWarning();
    }

    /** @deprecated Use foreignAccountWarningMessage() */
    public function relatedCompanyAccountWarningMessage(): ?string
    {
        return $this->foreignAccountWarningMessage();
    }

    public function hasFinanceDetailsWarning(): bool
    {
        $this->loadMissing('financeLines');

        if ($this->financeLines->isEmpty()) {
            return true;
        }

        $creditTotal = round((float) $this->financeLines->sum('credit'), 2);
        $debitTotal = round((float) $this->financeLines->sum('debit'), 2);

        return abs($creditTotal - $debitTotal) >= 0.005;
    }

    public function financeDetailsWarningMessage(): string
    {
        $this->loadMissing('financeLines');

        if ($this->financeLines->isEmpty()) {
            return 'No finance lines entered.';
        }

        $creditTotal = round((float) $this->financeLines->sum('credit'), 2);
        $debitTotal = round((float) $this->financeLines->sum('debit'), 2);

        if (abs($creditTotal - $debitTotal) >= 0.005) {
            return 'Debit and credit totals are not equal.';
        }

        return 'Finance details need attention.';
    }
}
