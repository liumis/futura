<x-filament-panels::page>
    <div class="invoices-page">
    <section class="invoices-panel invoices-panel--upload">
        <header class="invoices-panel__header">
            <div>
                <p class="invoices-panel__eyebrow">Import</p>
                <h2 class="invoices-panel__title">Upload invoices</h2>
            </div>
            <p class="invoices-panel__hint">Drop PDFs, then process — drafts stay private until you confirm.</p>
        </header>
        <form
            wire:submit="importBulkUploads"
            class="invoices-panel__body space-y-3"
            x-data="invoiceBulkProcess"
            x-on:submit="importing = true"
            x-on:bulk-import-finished="importing = false; $nextTick(() => syncFromPond())"
            x-on:livewire-upload-start.window="syncFromPond()"
            x-on:livewire-upload-finish.window="syncFromPond()"
            x-on:livewire-upload-error.window="syncFromPond()"
            x-on:livewire-upload-cancel.window="syncFromPond()"
        >
            {{ $this->bulkUploadForm }}

            @if (filled($bulkImportFlash))
                <div
                    class="invoices-flash"
                    role="status"
                >
                    <p class="min-w-0 flex-1">{{ $bulkImportFlash }}</p>
                    <div class="flex shrink-0 flex-wrap items-center gap-2">
                        <x-filament::button
                            type="button"
                            size="sm"
                            color="gray"
                            icon="heroicon-o-clipboard-document-check"
                            wire:click="showReviewQueue"
                        >
                            Review drafts
                        </x-filament::button>
                        <x-filament::button
                            type="button"
                            size="sm"
                            color="gray"
                            icon="heroicon-o-arrow-path"
                            wire:click="refreshList"
                            wire:loading.attr="disabled"
                            wire:target="refreshList"
                        >
                            Refresh OCR
                        </x-filament::button>
                    </div>
                </div>
            @endif

            <div class="flex flex-col items-stretch gap-2">
                <p class="invoices-panel__status" x-text="statusText"></p>
                <button
                    type="submit"
                    wire:loading.attr="disabled"
                    wire:target="importBulkUploads"
                    x-bind:disabled="! canProcess"
                    x-bind:class="canProcess ? 'is-ready' : 'is-blocked'"
                    class="invoice-bulk-process-btn inline-flex w-full flex-row items-center justify-center gap-3 bg-primary-600 text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-[#EB8027]/
                >
                    <span
                        x-show="importing"
                        class="inline-flex flex-row items-center justify-center gap-3"
                        style="display: none;"
                    >
                        <x-filament::loading-indicator class="h-7 w-7 shrink-0" />
                        <span>Starting import…</span>
                    </span>
                    <span
                        x-show="! importing && uploading"
                        class="inline-flex flex-row items-center justify-center gap-3"
                        style="display: none;"
                    >
                        <x-filament::loading-indicator class="h-7 w-7 shrink-0" />
                        <span>Uploading files…</span>
                    </span>
                    <span
                        x-show="! importing && ! uploading"
                        class="inline-flex flex-row items-center justify-center gap-3"
                    >
                        <x-filament::icon icon="heroicon-o-play" class="h-8 w-8 shrink-0" />
                        <span x-text="processLabel">2. Process files</span>
                    </span>
                </button>
            </div>
        </form>
    </section>

    @script
    <script>
        Alpine.data('invoiceBulkProcess', () => {
            const busyStatuses = new Set([1, 3, 4, 8]) // INIT, PROCESSING_QUEUED, PROCESSING, LOADING

            return {
                uploading: false,
                importing: false,
                readyCount: 0,
                totalCount: 0,
                _timer: null,

                get canProcess() {
                    return ! this.uploading && ! this.importing && this.readyCount > 0
                },

                get processLabel() {
                    if (this.importing) {
                        return 'Starting import…'
                    }

                    if (this.readyCount < 1) {
                        return '2. Process files'
                    }

                    return this.readyCount === 1
                        ? '2. Process 1 file'
                        : `2. Process ${this.readyCount} files`
                },

                get statusText() {
                    if (this.importing) {
                        return 'Queuing OCR/AI import — please wait.'
                    }

                    if (this.uploading) {
                        return 'Wait — files are still uploading. Process unlocks when they turn green.'
                    }

                    if (this.readyCount > 0) {
                        return `${this.readyCount} file(s) ready — click Process to create draft invoices.`
                    }

                    return 'Step 2: after files show green, click Process.'
                },

                init() {
                    this.syncFromPond()

                    const events = [
                        'FilePond:init',
                        'FilePond:addfile',
                        'FilePond:addfilestart',
                        'FilePond:processfilestart',
                        'FilePond:processfile',
                        'FilePond:processfileprogress',
                        'FilePond:processfileabort',
                        'FilePond:processfilerevert',
                        'FilePond:removefile',
                        'FilePond:updatefiles',
                        'FilePond:error',
                    ]

                    events.forEach((name) => {
                        this.$el.addEventListener(name, () => {
                            this.$nextTick(() => this.syncFromPond())
                        })
                    })

                    this._timer = setInterval(() => this.syncFromPond(), 400)
                },

                destroy() {
                    if (this._timer) {
                        clearInterval(this._timer)
                    }
                },

                syncFromPond() {
                    const FilePond = window.FilePond
                    if (! FilePond) {
                        return
                    }

                    const roots = this.$el.querySelectorAll('.filepond--root')
                    let uploading = false
                    let readyCount = 0
                    let totalCount = 0

                    roots.forEach((root) => {
                        const pond = FilePond.find(root)
                        if (! pond) {
                            return
                        }

                        pond.getFiles().forEach((file) => {
                            totalCount++
                            const status = file.status

                            if (busyStatuses.has(status)) {
                                uploading = true

                                return
                            }

                            // IDLE (2) or PROCESSING_COMPLETE (5)
                            if (status === 2 || status === 5) {
                                readyCount++
                            }
                        })
                    })

                    this.uploading = uploading
                    this.readyCount = readyCount
                    this.totalCount = totalCount
                },
            }
        })
    </script>
    @endscript

    <section class="invoices-panel invoices-panel--filters">
        <header class="invoices-panel__header">
            <div>
                <p class="invoices-panel__eyebrow">Workspace</p>
                <h2 class="invoices-panel__title">Filters &amp; payments</h2>
            </div>
            <div class="invoices-panel__actions">
                <x-filament::button
                    type="button"
                    color="gray"
                    icon="heroicon-o-arrow-path"
                    wire:click="refreshList"
                    wire:loading.attr="disabled"
                >
                    Refresh
                </x-filament::button>
                <x-filament::button
                    type="button"
                    color="gray"
                    icon="heroicon-o-x-mark"
                    wire:click="resetFilters"
                    wire:loading.attr="disabled"
                >
                    Reset
                </x-filament::button>
                <x-filament::button
                    type="button"
                    color="primary"
                    icon="heroicon-o-check-badge"
                    wire:click="scanAndMarkPaid"
                    wire:confirm="Scan bank statements for unpaid invoices and mark confident matches as paid?"
                    wire:loading.attr="disabled"
                    title="Find confident bank matches and mark invoices paid"
                >
                    Scan &amp; mark paid
                </x-filament::button>
                <x-filament::button
                    type="button"
                    color="gray"
                    icon="heroicon-o-magnifying-glass-circle"
                    wire:click="scanSuggestedPayments"
                    wire:loading.attr="disabled"
                    title="Find suggested bank matches for review (without marking yet)"
                >
                    Scan for review
                </x-filament::button>
                <x-filament::button
                    type="button"
                    color="gray"
                    icon="heroicon-o-link"
                    wire:click="confirmAllSuggestedPayments"
                    wire:confirm="Link every invoice that currently has a suggested bank payment?"
                    wire:loading.attr="disabled"
                    title="Link every invoice that currently has a suggested bank payment"
                >
                    Confirm suggested
                </x-filament::button>
            </div>
        </header>
        <div class="invoices-panel__body">
            {{ $this->filtersForm }}
        </div>
    </section>

    <div
        id="invoice-review-queue"
        class="invoice-table-wrap invoices-table-wrap invoices-panel invoices-panel--table scroll-mt-4"
        x-on:scroll-to-review-queue.window="$el.scrollIntoView({ behavior: 'smooth', block: 'start' })"
    >
        @php
            $invoices = $this->getInvoices();
            $categoryGroups = $this->financeCategorySelectOptions();
        @endphp
        @if ($this->isInvoiceListTruncated())
            <div class="border-b border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900 dark:border-amber-900/40 dark:bg-amber-950/40 dark:text-amber-100">
                Showing {{ $invoices->count() }} of {{ number_format($this->filteredRowCount) }} invoices
                (cap {{ $this->invoiceListCap() }}). Narrow Month or search — loading everything times out behind Cloudflare.
            </div>
        @endif
        <table class="invoice-table invoices-table w-full text-sm">
            <colgroup>
                <col class="inv-col-check" />
                <col class="inv-col-buyer" />
                <col class="inv-col-number" />
                <col class="inv-col-date" />
                <col class="inv-col-term" />
                <col class="inv-col-sum" />
                <col class="inv-col-sum" />
                <col class="inv-col-paid" />
                <col class="inv-col-pay" />
                <col class="inv-col-bank" />
                <col class="inv-col-category" />
                <col class="inv-col-comment" />
                <col class="inv-col-docs" />
                <col class="inv-col-actions" />
            </colgroup>
            <thead class="bg-gray-50 dark:bg-gray-800">
                <tr>
                    <th class="inv-th inv-th--check">
                        <input
                            type="checkbox"
                            wire:click.prevent="toggleSelectAllInvoices"
                            @checked($this->selectAllInvoices)
                            @disabled($invoices->isEmpty())
                            class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800"
                            title="Select all"
                        >
                    </th>
                    @php
                        $sortableHeaders = [
                            'buyer' => ['label' => 'Customer / supplier', 'align' => 'left'],
                            'invoice_number' => ['label' => 'Invoice no', 'align' => 'left'],
                        ];
                    @endphp
                    @foreach ($sortableHeaders as $column => $meta)
                        <th class="inv-th text-{{ $meta['align'] }}">
                            <button
                                type="button"
                                wire:click="sortBy('{{ $column }}')"
                                class="inline-flex items-center gap-1 hover:text-primary-600 dark:hover:text-primary-400"
                                title="Sort by {{ $meta['label'] }}"
                            >
                                <span>{{ $meta['label'] }}</span>
                                @if ($this->isSortedBy($column))
                                    @if ($this->sortDirectionFor($column) === 'asc')
                                        <x-heroicon-m-chevron-up class="h-3.5 w-3.5" />
                                    @else
                                        <x-heroicon-m-chevron-down class="h-3.5 w-3.5" />
                                    @endif
                                @else
                                    <x-heroicon-m-chevron-up-down class="h-3.5 w-3.5 text-gray-400" />
                                @endif
                            </button>
                        </th>
                    @endforeach
                    <th class="inv-th">
                        <button
                            type="button"
                            wire:click="sortBy('invoice_date')"
                            class="inline-flex items-center gap-1 hover:text-primary-600 dark:hover:text-primary-400"
                            title="Sort by invoice date"
                        >
                            <span>Date</span>
                            @if ($this->isSortedBy('invoice_date'))
                                @if ($this->sortDirectionFor('invoice_date') === 'asc')
                                    <x-heroicon-m-chevron-up class="h-3.5 w-3.5" />
                                @else
                                    <x-heroicon-m-chevron-down class="h-3.5 w-3.5" />
                                @endif
                            @else
                                <x-heroicon-m-chevron-up-down class="h-3.5 w-3.5 text-gray-400" />
                            @endif
                        </button>
                    </th>
                    <th class="inv-th inv-th--term whitespace-nowrap" title="Due / payment date from invoice date + term days. Double-click to edit term (also updates supplier default).">
                        Payment date
                    </th>
                    <th class="inv-th inv-th--num">
                        <button
                            type="button"
                            wire:click="sortBy('sum_without_vat')"
                            class="inline-flex items-center gap-1 hover:text-primary-600 dark:hover:text-primary-400"
                            title="Sort by sum"
                        >
                            <span>No VAT</span>
                            @if ($this->isSortedBy('sum_without_vat'))
                                @if ($this->sortDirectionFor('sum_without_vat') === 'asc')
                                    <x-heroicon-m-chevron-up class="h-3.5 w-3.5" />
                                @else
                                    <x-heroicon-m-chevron-down class="h-3.5 w-3.5" />
                                @endif
                            @else
                                <x-heroicon-m-chevron-up-down class="h-3.5 w-3.5 text-gray-400" />
                            @endif
                        </button>
                    </th>
                    <th class="inv-th inv-th--num">
                        <button
                            type="button"
                            wire:click="sortBy('vat')"
                            class="inline-flex items-center gap-1 hover:text-primary-600 dark:hover:text-primary-400"
                            title="Sort by PVM / VAT"
                        >
                            <span>PVM</span>
                            @if ($this->isSortedBy('vat'))
                                @if ($this->sortDirectionFor('vat') === 'asc')
                                    <x-heroicon-m-chevron-up class="h-3.5 w-3.5" />
                                @else
                                    <x-heroicon-m-chevron-down class="h-3.5 w-3.5" />
                                @endif
                            @else
                                <x-heroicon-m-chevron-up-down class="h-3.5 w-3.5 text-gray-400" />
                            @endif
                        </button>
                    </th>
                    <th class="inv-th inv-th--num">
                        <button
                            type="button"
                            wire:click="sortBy('sum_inc_vat')"
                            class="inline-flex items-center gap-1 hover:text-primary-600 dark:hover:text-primary-400"
                            title="Sort by total"
                        >
                            <span>Total</span>
                            @if ($this->isSortedBy('sum_inc_vat'))
                                @if ($this->sortDirectionFor('sum_inc_vat') === 'asc')
                                    <x-heroicon-m-chevron-up class="h-3.5 w-3.5" />
                                @else
                                    <x-heroicon-m-chevron-down class="h-3.5 w-3.5" />
                                @endif
                            @else
                                <x-heroicon-m-chevron-up-down class="h-3.5 w-3.5 text-gray-400" />
                            @endif
                        </button>
                    </th>
                    <th class="inv-th">
                        <button
                            type="button"
                            wire:click="sortBy('paid')"
                            class="inline-flex items-center gap-1 hover:text-primary-600 dark:hover:text-primary-400"
                            title="Sort by paid"
                        >
                            <span>Paid</span>
                            @if ($this->isSortedBy('paid'))
                                @if ($this->sortDirectionFor('paid') === 'asc')
                                    <x-heroicon-m-chevron-up class="h-3.5 w-3.5" />
                                @else
                                    <x-heroicon-m-chevron-down class="h-3.5 w-3.5" />
                                @endif
                            @else
                                <x-heroicon-m-chevron-up-down class="h-3.5 w-3.5 text-gray-400" />
                            @endif
                        </button>
                    </th>
                    <th class="inv-th inv-th--num whitespace-nowrap" title="SEPA amount when selected. Defaults to remaining balance — edit for a partial payment.">
                        Pay now
                    </th>
                    <th class="inv-th">Bank</th>
                    <th class="inv-th">
                        <button
                            type="button"
                            wire:click="sortBy('category')"
                            class="inline-flex items-center gap-1 hover:text-primary-600 dark:hover:text-primary-400"
                            title="Sort by category"
                        >
                            <span>Category</span>
                            @if ($this->isSortedBy('category'))
                                @if ($this->sortDirectionFor('category') === 'asc')
                                    <x-heroicon-m-chevron-up class="h-3.5 w-3.5" />
                                @else
                                    <x-heroicon-m-chevron-down class="h-3.5 w-3.5" />
                                @endif
                            @else
                                <x-heroicon-m-chevron-up-down class="h-3.5 w-3.5 text-gray-400" />
                            @endif
                        </button>
                    </th>
                    <th class="inv-th">Comment</th>
                    <th class="inv-th" title="Waybill / packing slip code and SharePoint files.">Packing</th>
                    <th class="inv-th" title="Mark History when CMR is not needed. Export sales otherwise need CMR.">CMR</th>
                    <th class="inv-th">Actions</th>
                </tr>
            </thead>
            <tbody class="bg-white dark:bg-gray-900">
                @if ($invoices->isEmpty())
                    <tr>
                        <td colspan="16" class="px-4 py-8 text-center text-gray-600 dark:text-gray-300">
                            @php
                                $monthLabel = $this->selectedMonthLabel();
                            @endphp
                            @if ($monthLabel !== null)
                                <p class="text-sm font-medium text-gray-900 dark:text-gray-100">
                                    No invoices for {{ $monthLabel }}.
                                </p>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                    Bulk uploads use the OCR invoice date, which may be an older month. Try All months or check the bell notifications.
                                </p>
                                <div class="mt-4 flex flex-wrap items-center justify-center gap-2">
                                    <x-filament::button type="button" color="primary" wire:click="showAllMonths">
                                        Show all months
                                    </x-filament::button>
                                    <x-filament::button type="button" color="gray" wire:click="resetFilters">
                                        Reset filters
                                    </x-filament::button>
                                </div>
                            @elseif ($this->hasActiveInvoiceFilters())
                                <p class="text-sm font-medium text-gray-900 dark:text-gray-100">
                                    No invoices match your filters.
                                </p>
                                <div class="mt-4">
                                    <x-filament::button type="button" color="gray" wire:click="resetFilters">
                                        Reset filters
                                    </x-filament::button>
                                </div>
                            @else
                                <p class="text-sm font-medium text-gray-900 dark:text-gray-100">
                                    No invoices uploaded yet.
                                </p>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                    Use Upload invoices above, then wait for the bell notification.
                                </p>
                            @endif
                        </td>
                    </tr>
                @else
                @foreach ($invoices as $invoice)
                    @php
                        $hasFinanceWarning = $invoice->hasFinanceDetailsWarning();
                        $foreignAccountWarning = $invoice->foreignAccountWarningMessage();
                        $financeKind = $invoice->isSupplierCreditNote()
                            ? 'income'
                            : $invoice->financeCategoryKind();
                        $amountKind = $invoice->displayAmountKind();
                    @endphp
                    <tr @class([
                        'invoice-row--warning' => $hasFinanceWarning || $foreignAccountWarning !== null,
                        'invoice-row--income bg-success-50/70 dark:bg-success-950/25' => $financeKind === 'income',
                        'invoice-row--expense bg-rose-50/80 dark:bg-rose-950/30' => $financeKind === 'expense',
                        'invoice-row--own-account bg-slate-50/90 dark:bg-slate-900/40' => $financeKind === 'own_account',
                        'invoice-row--missing' => $financeKind === null,
                    ])>
                        <td class="inv-td inv-td--check">
                            <input
                                type="checkbox"
                                value="{{ $invoice->getKey() }}"
                                wire:model.live="selectedInvoiceIds"
                                wire:key="invoice-check-{{ $invoice->getKey() }}"
                                class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800"
                            >
                        </td>
                        <td class="inv-td inv-td--buyer">
                            <div class="flex items-start gap-1.5 min-w-0">
                                @if ($hasFinanceWarning)
                                    <span
                                        class="mt-0.5 inline-flex shrink-0 text-danger-600 dark:text-danger-400"
                                        title="{{ $invoice->financeDetailsWarningMessage() }}"
                                    >
                                        <x-heroicon-o-exclamation-triangle class="h-4 w-4" />
                                    </span>
                                @endif
                                @if ($foreignAccountWarning)
                                    <span
                                        class="mt-0.5 inline-flex shrink-0 text-amber-600 dark:text-amber-400"
                                        title="{{ $foreignAccountWarning }}"
                                    >
                                        <x-heroicon-o-building-office-2 class="h-4 w-4" />
                                    </span>
                                @endif
                                <div
                                    wire:key="inv-counterpart-{{ $invoice->getKey() }}"
                                    class="bs-inline-edit min-w-0 flex-1"
                                    x-data="{
                                        editing: false,
                                        saving: false,
                                        value: @js($invoice->counterpartLabel()),
                                        draft: '',
                                        start() {
                                            const current = this.value === '—' ? '' : (this.value ?? '');
                                            this.draft = current;
                                            this.editing = true;
                                            this.$nextTick(() => this.$refs.input?.focus());
                                        },
                                        cancel() {
                                            this.editing = false;
                                            this.saving = false;
                                        },
                                        async save() {
                                            const next = (this.draft ?? '').trim();
                                            const current = (this.value === '—' ? '' : (this.value ?? '')).trim();
                                            if (next === current) {
                                                this.editing = false;
                                                return;
                                            }
                                            this.saving = true;
                                            try {
                                                const saved = await $wire.updateInvoiceCounterpart({{ $invoice->getKey() }}, next === '' ? null : next);
                                                if (! saved) {
                                                    return;
                                                }
                                                this.value = saved.label || next;
                                                this.editing = false;
                                            } finally {
                                                this.saving = false;
                                            }
                                        }
                                    }"
                                >
                                    <button
                                        type="button"
                                        x-show="! editing"
                                        @dblclick.prevent="start()"
                                        class="bs-inline-edit__trigger w-full text-left"
                                        title="Double-click to edit company"
                                    >
                                        <span x-text="value" class="inv-clamp bs-inline-edit__text" :title="value || ''">{{ $invoice->counterpartLabel() }}</span>
                                    </button>
                                    <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                        <input
                                            type="text"
                                            x-ref="input"
                                            x-model="draft"
                                            maxlength="255"
                                            class="bs-inline-edit__input"
                                            @keydown.enter.prevent="save()"
                                            @keydown.escape.prevent="cancel()"
                                        />
                                        <div class="bs-inline-edit__actions">
                                            <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                            <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td class="inv-td">
                            <div class="flex flex-col items-start gap-1">
                            @if ($invoice->isDraft())
                                <span
                                    class="inline-flex items-center gap-1 rounded-md bg-amber-50 px-1.5 py-0.5 text-[11px] font-medium text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                                    title="Waiting for review — open, check OCR/AI fields, then Confirm & publish"
                                >
                                    Review
                                </span>
                            @endif
                            @php
                                $invoiceLtPdfUrl = $invoice->canOpenLanguagePdf()
                                    ? $invoice->displayFileUrl('lt')
                                    : $invoice->languagePdfUrl('lt');
                                $invoiceEnPdfUrl = $invoice->canOpenLanguagePdf()
                                    ? $invoice->displayFileUrl('en')
                                    : $invoice->languagePdfUrl('en');
                                $invoicePdfUrl = $invoice->displayFileUrl();
                                $showBilingualPdfLinks = filled($invoiceLtPdfUrl) && filled($invoiceEnPdfUrl)
                                    && $invoice->canOpenLanguagePdf();
                                $invoiceOrderEditUrl = filled($invoice->order_id)
                                    ? \App\Filament\Admin\Resources\Orders\OrderResource::getUrl('edit', ['record' => $invoice->order_id])
                                    : null;
                            @endphp
                            <div
                                wire:key="inv-number-{{ $invoice->getKey() }}"
                                class="bs-inline-edit"
                                x-data="{
                                    editing: false,
                                    saving: false,
                                    value: @js($invoice->invoice_number),
                                    draft: '',
                                    start() {
                                        this.draft = this.value ?? '';
                                        this.editing = true;
                                        this.$nextTick(() => this.$refs.input?.focus());
                                    },
                                    cancel() {
                                        this.editing = false;
                                        this.saving = false;
                                    },
                                    async save() {
                                        const next = (this.draft ?? '').trim();
                                        const current = (this.value ?? '').trim();
                                        if (next === current) {
                                            this.editing = false;
                                            return;
                                        }
                                        this.saving = true;
                                        try {
                                            const saved = await $wire.updateInvoiceNumber({{ $invoice->getKey() }}, next === '' ? null : next);
                                            if (! saved) {
                                                return;
                                            }
                                            this.value = next === '' ? null : next;
                                            this.editing = false;
                                        } finally {
                                            this.saving = false;
                                        }
                                    }
                                }"
                            >
                                <div x-show="! editing" class="flex min-w-0 flex-col items-start gap-1">
                                    <button
                                        type="button"
                                        @dblclick.prevent="start()"
                                        class="bs-inline-edit__trigger min-w-0 max-w-full text-left"
                                        title="Double-click to edit invoice number"
                                    >
                                        <span x-show="value" x-text="value" class="bs-inline-edit__text inv-clamp font-medium text-gray-900 dark:text-gray-100" :title="value || ''"></span>
                                        <span x-show="! value" class="bs-inline-edit__placeholder">Add number</span>
                                    </button>
                                    <div class="flex flex-nowrap items-center gap-0.5">
                                        @if ($showBilingualPdfLinks)
                                            <a
                                                href="{{ $invoiceLtPdfUrl }}"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                title="Open Lithuanian PDF"
                                                class="inline-flex items-center rounded-md px-1 py-0.5 text-[11px] font-semibold text-primary-600 transition hover:bg-primary-50 dark:text-primary-400 dark:hover:bg-primary-950/40"
                                            >LT</a>
                                            <span class="text-[11px] text-gray-300 dark:text-gray-600">/</span>
                                            <a
                                                href="{{ $invoiceEnPdfUrl }}"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                title="Open English PDF"
                                                class="inline-flex items-center rounded-md px-1 py-0.5 text-[11px] font-semibold text-primary-600 transition hover:bg-primary-50 dark:text-primary-400 dark:hover:bg-primary-950/40"
                                            >EN</a>
                                        @elseif (filled($invoicePdfUrl))
                                            <a
                                                href="{{ $invoicePdfUrl }}"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                title="Open invoice PDF / SharePoint"
                                                class="inline-flex items-center rounded-md p-0.5 text-primary-600 transition hover:bg-primary-50 dark:text-primary-400 dark:hover:bg-primary-950/40"
                                            >
                                                <x-heroicon-o-document-text class="h-4 w-4" />
                                                <span class="sr-only">Open PDF</span>
                                            </a>
                                        @endif
                                        <button
                                            type="button"
                                            wire:click="mountAction('invoiceDetails', { invoiceId: {{ $invoice->getKey() }} })"
                                            title="Edit invoice"
                                            class="inline-flex items-center rounded-md p-0.5 text-gray-500 transition hover:bg-gray-100 hover:text-primary-600 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-primary-400"
                                        >
                                            <x-heroicon-o-pencil-square class="h-4 w-4" />
                                            <span class="sr-only">Edit invoice</span>
                                        </button>
                                        @if (filled($invoiceOrderEditUrl))
                                            <a
                                                href="{{ $invoiceOrderEditUrl }}"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                title="Edit order"
                                                class="inline-flex items-center rounded-md p-0.5 text-gray-500 transition hover:bg-gray-100 hover:text-primary-600 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-primary-400"
                                            >
                                                <x-heroicon-o-shopping-bag class="h-4 w-4" />
                                                <span class="sr-only">Edit order</span>
                                            </a>
                                        @endif
                                    </div>
                                </div>
                                <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                    <input
                                        type="text"
                                        x-ref="input"
                                        x-model="draft"
                                        maxlength="255"
                                        class="bs-inline-edit__input"
                                        @keydown.enter.prevent="save()"
                                        @keydown.escape.prevent="cancel()"
                                    />
                                    <div class="bs-inline-edit__actions">
                                        <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                        <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                    </div>
                                </div>
                            </div>
                            </div>
                        </td>
                        <td class="inv-td inv-td--date">
                            <div
                                wire:key="inv-date-{{ $invoice->getKey() }}"
                                class="bs-inline-edit"
                                x-data="{
                                    editing: false,
                                    saving: false,
                                    value: @js(optional($invoice->invoice_date)->format('Y-m-d')),
                                    draft: '',
                                    start() {
                                        this.draft = this.value ?? '';
                                        this.editing = true;
                                        this.$nextTick(() => this.$refs.input?.focus());
                                    },
                                    cancel() {
                                        this.editing = false;
                                        this.saving = false;
                                    },
                                    async save() {
                                        const next = (this.draft ?? '').trim();
                                        const current = (this.value ?? '').trim();
                                        if (next === current) {
                                            this.editing = false;
                                            return;
                                        }
                                        this.saving = true;
                                        try {
                                            const saved = await $wire.updateInvoiceDate({{ $invoice->getKey() }}, next === '' ? null : next);
                                            if (! saved) {
                                                return;
                                            }
                                            this.value = next === '' ? null : next;
                                            this.editing = false;
                                        } finally {
                                            this.saving = false;
                                        }
                                    }
                                }"
                            >
                                <button
                                    type="button"
                                    x-show="! editing"
                                    @dblclick.prevent="start()"
                                    class="bs-inline-edit__trigger text-left"
                                    title="Double-click to edit invoice date"
                                >
                                    <span
                                        x-show="value"
                                        x-text="value"
                                        class="inv-date-stack__inv tabular-nums whitespace-nowrap bs-inline-edit__text"
                                    ></span>
                                    <span x-show="! value" class="bs-inline-edit__placeholder">Add date</span>
                                </button>
                                <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                    <x-iso-date-input
                                        x-ref="input"
                                        x-model="draft"
                                        class="bs-inline-edit__input"
                                        @keydown.enter.prevent="save()"
                                        @keydown.escape.prevent="cancel()"
                                    />
                                    <div class="bs-inline-edit__actions">
                                        <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                        <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td class="inv-td inv-td--term">
                            @php
                                $termDays = $invoice->effectivePaymentTermDays();
                                $daysLeft = $invoice->daysUntilDue();
                                $dueLabel = optional($invoice->dueDate())?->format('Y-m-d');
                                $isPaid = $invoice->isFullyPaid();
                                if ($isPaid) {
                                    $remainingText = 'paid';
                                    $remainingClass = 'text-gray-400 dark:text-gray-500';
                                } elseif ($daysLeft === null) {
                                    $remainingText = '—';
                                    $remainingClass = 'text-gray-400';
                                } elseif ($daysLeft < 0) {
                                    $remainingText = abs($daysLeft).' overdue';
                                    $remainingClass = 'text-danger-600 dark:text-danger-400 font-medium';
                                } elseif ($daysLeft === 0) {
                                    $remainingText = 'due today';
                                    $remainingClass = 'text-amber-600 dark:text-amber-400 font-medium';
                                } elseif ($daysLeft <= 7) {
                                    $remainingText = $daysLeft.' left';
                                    $remainingClass = 'text-amber-600 dark:text-amber-400 font-medium';
                                } else {
                                    $remainingText = $daysLeft.' left';
                                    $remainingClass = 'text-gray-500 dark:text-gray-400';
                                }
                            @endphp
                            <div
                                wire:key="inv-term-{{ $invoice->getKey() }}"
                                class="bs-inline-edit"
                                x-data="{
                                    editing: false,
                                    saving: false,
                                    term: {{ (int) $termDays }},
                                    daysLeft: {{ $daysLeft === null ? 'null' : (int) $daysLeft }},
                                    dueDate: @js($dueLabel),
                                    paid: {{ $isPaid ? 'true' : 'false' }},
                                    remainingText: @js($remainingText),
                                    remainingClass: @js($remainingClass),
                                    draft: '',
                                    start() {
                                        this.draft = String(this.term ?? '');
                                        this.editing = true;
                                        this.$nextTick(() => this.$refs.input?.focus());
                                    },
                                    cancel() {
                                        this.editing = false;
                                        this.saving = false;
                                    },
                                    refreshRemaining() {
                                        if (this.paid) {
                                            this.remainingText = 'paid';
                                            this.remainingClass = 'text-gray-400 dark:text-gray-500';
                                            return;
                                        }
                                        if (this.daysLeft === null) {
                                            this.remainingText = '—';
                                            this.remainingClass = 'text-gray-400';
                                            return;
                                        }
                                        if (this.daysLeft < 0) {
                                            this.remainingText = Math.abs(this.daysLeft) + ' overdue';
                                            this.remainingClass = 'text-danger-600 dark:text-danger-400 font-medium';
                                            return;
                                        }
                                        if (this.daysLeft === 0) {
                                            this.remainingText = 'due today';
                                            this.remainingClass = 'text-amber-600 dark:text-amber-400 font-medium';
                                            return;
                                        }
                                        this.remainingText = this.daysLeft + ' left';
                                        this.remainingClass = this.daysLeft <= 7
                                            ? 'text-amber-600 dark:text-amber-400 font-medium'
                                            : 'text-gray-500 dark:text-gray-400';
                                    },
                                    async save() {
                                        const raw = (this.draft ?? '').trim();
                                        const next = raw === '' ? null : Number(raw);
                                        if (raw !== '' && (! Number.isFinite(next) || next < 0 || ! Number.isInteger(next))) {
                                            return;
                                        }
                                        if (next !== null && next === this.term) {
                                            this.editing = false;
                                            return;
                                        }
                                        this.saving = true;
                                        try {
                                            const saved = await $wire.updateInvoicePaymentTerm({{ $invoice->getKey() }}, next);
                                            if (! saved) {
                                                return;
                                            }
                                            this.term = saved.payment_term;
                                            this.daysLeft = saved.days_until_due;
                                            this.dueDate = saved.due_date;
                                            this.refreshRemaining();
                                            this.editing = false;
                                        } finally {
                                            this.saving = false;
                                        }
                                    }
                                }"
                            >
                                <button
                                    type="button"
                                    x-show="! editing"
                                    @dblclick.prevent="start()"
                                    class="bs-inline-edit__trigger w-full text-left"
                                    title="{{ ($dueLabel ? 'Payment date '.$dueLabel.'. ' : '') }}{{ $termDays }}d term. Double-click to edit term (also updates supplier default)"
                                >
                                    <span class="flex flex-col items-start gap-0.5 leading-tight">
                                        <span class="tabular-nums whitespace-nowrap font-semibold text-primary-700 dark:text-primary-300" x-text="dueDate || '—'">{{ $dueLabel ?: '—' }}</span>
                                        <span class="text-[11px] tabular-nums text-gray-600 dark:text-gray-300">
                                            <span x-text="term + 'd'">{{ $termDays }}d</span>
                                            <span aria-hidden="true"> · </span>
                                            <span class="{{ $remainingClass }}" :class="remainingClass" x-text="remainingText">{{ $remainingText }}</span>
                                        </span>
                                    </span>
                                </button>
                                <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                    <input
                                        type="number"
                                        min="0"
                                        step="1"
                                        x-ref="input"
                                        x-model="draft"
                                        class="bs-inline-edit__input w-16"
                                        @keydown.enter.prevent="save()"
                                        @keydown.escape.prevent="cancel()"
                                    />
                                    <div class="bs-inline-edit__actions">
                                        <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                        <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                    </div>
                                </div>
                            </div>
                        </td>
                        @php
                            $unusualLtVat = $invoice->hasUnusualLithuaniaVatRate();
                            $unusualLtVatMessage = $unusualLtVat ? $invoice->unusualLithuaniaVatWarningMessage() : null;
                            $sumWithoutDisplay = match ($amountKind) {
                                'income' => '+'.\App\Support\Money::format($invoice->sum_without_vat, 2, $invoice->currencyCode()),
                                'expense' => '−'.\App\Support\Money::format($invoice->sum_without_vat, 2, $invoice->currencyCode()),
                                default => \App\Support\Money::format($invoice->sum_without_vat, 2, $invoice->currencyCode()),
                            };
                            $vatDisplay = match ($amountKind) {
                                'income' => '+'.\App\Support\Money::format($invoice->vat, 2, $invoice->currencyCode()),
                                'expense' => '−'.\App\Support\Money::format($invoice->vat, 2, $invoice->currencyCode()),
                                default => \App\Support\Money::format($invoice->vat, 2, $invoice->currencyCode()),
                            };
                            $sumIncDisplay = match ($amountKind) {
                                'income' => '+'.\App\Support\Money::format($invoice->sum_inc_vat, 2, $invoice->currencyCode()),
                                'expense' => '−'.\App\Support\Money::format($invoice->sum_inc_vat, 2, $invoice->currencyCode()),
                                default => \App\Support\Money::format($invoice->sum_inc_vat, 2, $invoice->currencyCode()),
                            };
                        @endphp
                        <td @class([
                            'inv-td inv-td--num font-medium tabular-nums',
                            'text-success-700 dark:text-success-400' => $amountKind === 'income',
                            'text-rose-700 dark:text-rose-400' => $amountKind === 'expense',
                            'text-slate-700 dark:text-slate-300' => $financeKind === 'own_account',
                            'text-gray-700 dark:text-gray-200' => $amountKind === null && $financeKind !== 'own_account',
                        ])>
                            <div
                                wire:key="inv-sum-without-{{ $invoice->getKey() }}"
                                class="bs-inline-edit inv-sum-edit"
                                x-data="{
                                    editing: false,
                                    saving: false,
                                    draft: '',
                                    start() {
                                        this.draft = @js(number_format((float) $invoice->sum_without_vat, 2, '.', ''));
                                        this.editing = true;
                                        this.$nextTick(() => this.$refs.input?.focus());
                                    },
                                    cancel() {
                                        this.editing = false;
                                        this.saving = false;
                                    },
                                    async save() {
                                        this.saving = true;
                                        try {
                                            const saved = await $wire.updateInvoiceSum({{ $invoice->getKey() }}, 'sum_without_vat', this.draft);
                                            if (! saved) {
                                                return;
                                            }
                                            this.editing = false;
                                        } finally {
                                            this.saving = false;
                                        }
                                    }
                                }"
                            >
                                <button
                                    type="button"
                                    x-show="! editing"
                                    @dblclick.prevent="start()"
                                    @class([
                                        'bs-inline-edit__trigger text-right',
                                        'inv-sum-edit__trigger--warn' => $unusualLtVat,
                                    ])
                                    title="{{ $unusualLtVat ? $unusualLtVatMessage.' Double-click to edit sum without VAT' : 'Double-click to edit sum without VAT' }}"
                                >
                                    <span class="bs-inline-edit__text whitespace-nowrap">{{ $sumWithoutDisplay }}</span>
                                </button>
                                <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        x-ref="input"
                                        x-model="draft"
                                        class="bs-inline-edit__input w-28 text-right"
                                        @keydown.enter.prevent="save()"
                                        @keydown.escape.prevent="cancel()"
                                    />
                                    <div class="bs-inline-edit__actions">
                                        <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                        <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                    </div>
                                </div>
                            </div>
                        </td>
                        @php
                            $invoiceVatRate = $invoice->vatRate;
                            $invoiceVatRateId = $invoice->vat_rate_id !== null ? (int) $invoice->vat_rate_id : null;
                            $invoiceVatClassificator = $invoiceVatRate instanceof \App\Models\VatRate
                                ? (string) $invoiceVatRate->classificator
                                : '—';
                        @endphp
                        <td @class([
                            'inv-td inv-td--num font-medium tabular-nums whitespace-nowrap',
                            'text-success-700 dark:text-success-400' => $amountKind === 'income',
                            'text-rose-700 dark:text-rose-400' => $amountKind === 'expense',
                            'text-slate-700 dark:text-slate-300' => $financeKind === 'own_account',
                            'text-gray-700 dark:text-gray-200' => $amountKind === null && $financeKind !== 'own_account',
                        ])>
                            <div class="flex flex-col items-end gap-0.5">
                                <div
                                    wire:key="inv-vat-amount-{{ $invoice->getKey() }}"
                                    class="bs-inline-edit inv-sum-edit"
                                    x-data="{
                                        editing: false,
                                        saving: false,
                                        draft: '',
                                        start() {
                                            this.draft = @js(number_format((float) $invoice->vat, 2, '.', ''));
                                            this.editing = true;
                                            this.$nextTick(() => this.$refs.input?.focus());
                                        },
                                        cancel() {
                                            this.editing = false;
                                            this.saving = false;
                                        },
                                        async save() {
                                            this.saving = true;
                                            try {
                                                const saved = await $wire.updateInvoiceSum({{ $invoice->getKey() }}, 'vat', this.draft);
                                                if (! saved) {
                                                    return;
                                                }
                                                this.editing = false;
                                            } finally {
                                                this.saving = false;
                                            }
                                        }
                                    }"
                                >
                                    <button
                                        type="button"
                                        x-show="! editing"
                                        @dblclick.prevent="start()"
                                        class="bs-inline-edit__trigger text-right"
                                        title="Double-click to edit VAT amount"
                                    >
                                        <span class="bs-inline-edit__text whitespace-nowrap">{{ $vatDisplay }}</span>
                                    </button>
                                    <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            x-ref="input"
                                            x-model="draft"
                                            class="bs-inline-edit__input w-28 text-right"
                                            @keydown.enter.prevent="save()"
                                            @keydown.escape.prevent="cancel()"
                                        />
                                        <div class="bs-inline-edit__actions">
                                            <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                            <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                        </div>
                                    </div>
                                </div>

                                <div
                                    wire:key="inv-vat-rate-{{ $invoice->getKey() }}"
                                    class="bs-inline-edit inv-vat-rate-edit"
                                    x-data="{
                                        editing: false,
                                        saving: false,
                                        draft: @js($invoiceVatRateId !== null ? (string) $invoiceVatRateId : ''),
                                        options: @js($this->vatRateSelectOptions()),
                                        start() {
                                            this.draft = @js($invoiceVatRateId !== null ? (string) $invoiceVatRateId : '');
                                            this.editing = true;
                                            this.$nextTick(() => this.$refs.input?.focus());
                                        },
                                        cancel() {
                                            this.editing = false;
                                            this.saving = false;
                                        },
                                        async save() {
                                            this.saving = true;
                                            try {
                                                const saved = await $wire.updateInvoiceVatRate(
                                                    {{ $invoice->getKey() }},
                                                    this.draft === '' ? null : this.draft
                                                );
                                                if (! saved) {
                                                    return;
                                                }
                                                this.editing = false;
                                            } finally {
                                                this.saving = false;
                                            }
                                        }
                                    }"
                                >
                                    <button
                                        type="button"
                                        x-show="! editing"
                                        @dblclick.prevent="start()"
                                        class="bs-inline-edit__trigger text-right"
                                        title="Double-click to change PVM classificator for this invoice"
                                    >
                                        <span class="bs-inline-edit__text block text-[11px] font-medium tracking-wide text-gray-500 dark:text-gray-400">{{ $invoiceVatClassificator }}</span>
                                    </button>
                                    <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                        <select
                                            x-ref="input"
                                            x-model="draft"
                                            class="bs-inline-edit__input w-40 text-left"
                                            @keydown.enter.prevent="save()"
                                            @keydown.escape.prevent="cancel()"
                                        >
                                            <option value="">—</option>
                                            <template x-for="(label, id) in options" :key="id">
                                                <option :value="id" x-text="label"></option>
                                            </template>
                                        </select>
                                        <div class="bs-inline-edit__actions">
                                            <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                            <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td @class([
                            'inv-td inv-td--num font-medium tabular-nums',
                            'text-success-700 dark:text-success-400' => $amountKind === 'income',
                            'text-rose-700 dark:text-rose-400' => $amountKind === 'expense',
                            'text-slate-700 dark:text-slate-300' => $financeKind === 'own_account',
                            'text-gray-700 dark:text-gray-200' => $amountKind === null && $financeKind !== 'own_account',
                        ])>
                            <div
                                wire:key="inv-sum-inc-{{ $invoice->getKey() }}"
                                class="bs-inline-edit inv-sum-edit"
                                x-data="{
                                    editing: false,
                                    saving: false,
                                    draft: '',
                                    start() {
                                        this.draft = @js(number_format((float) $invoice->sum_inc_vat, 2, '.', ''));
                                        this.editing = true;
                                        this.$nextTick(() => this.$refs.input?.focus());
                                    },
                                    cancel() {
                                        this.editing = false;
                                        this.saving = false;
                                    },
                                    async save() {
                                        this.saving = true;
                                        try {
                                            const saved = await $wire.updateInvoiceSum({{ $invoice->getKey() }}, 'sum_inc_vat', this.draft);
                                            if (! saved) {
                                                return;
                                            }
                                            this.editing = false;
                                        } finally {
                                            this.saving = false;
                                        }
                                    }
                                }"
                            >
                                <button
                                    type="button"
                                    x-show="! editing"
                                    @dblclick.prevent="start()"
                                    class="bs-inline-edit__trigger text-right"
                                    title="Double-click to edit sum inc. VAT"
                                >
                                    <span class="bs-inline-edit__text whitespace-nowrap">{{ $sumIncDisplay }}</span>
                                    @if (! $invoice->isEuroCurrency() && $invoice->sum_inc_vat_eur !== null)
                                        <div class="text-[10px] font-normal text-gray-500 dark:text-gray-400">
                                            ≈ {{ \App\Support\Money::format($invoice->sum_inc_vat_eur, 2, 'EUR') }}
                                        </div>
                                    @endif
                                </button>
                                <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        x-ref="input"
                                        x-model="draft"
                                        class="bs-inline-edit__input w-28 text-right"
                                        @keydown.enter.prevent="save()"
                                        @keydown.escape.prevent="cancel()"
                                    />
                                    <div class="bs-inline-edit__actions">
                                        <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                        <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td class="inv-td">
                            @if ($invoice->isFullyPaid())
                                <button
                                    type="button"
                                    wire:click="markInvoiceUnpaid({{ $invoice->getKey() }})"
                                    wire:confirm="Mark this invoice as unpaid? Paid amount will be cleared."
                                    class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 font-medium text-success-600 transition hover:bg-success-50 dark:text-success-400 dark:hover:bg-success-950/40"
                                    title="Paid {{ \App\Support\Money::format($invoice->paid_amount, 2, $invoice->currencyCode()) }} — click to mark unpaid"
                                >
                                    <x-heroicon-o-check class="h-4 w-4" />
                                    Yes
                                </button>
                            @elseif ($invoice->isPartlyPaid())
                                <div class="inline-flex flex-col items-start gap-1">
                                    <span
                                        class="inline-flex items-center gap-1 font-medium text-warning-600 dark:text-warning-400"
                                        title="{{ \App\Support\Money::format($invoice->paid_amount, 2, $invoice->currencyCode()) }} of {{ \App\Support\Money::format($invoice->sum_inc_vat, 2, $invoice->currencyCode()) }}"
                                    >
                                        <x-heroicon-o-minus-circle class="h-4 w-4" />
                                        Partly
                                    </span>
                                    <button
                                        type="button"
                                        wire:click="markInvoicePaid({{ $invoice->getKey() }})"
                                        wire:confirm="Mark as fully paid? Paid amount will be set to the invoice total."
                                        class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        Mark paid
                                    </button>
                                </div>
                            @else
                                <button
                                    type="button"
                                    wire:click="markInvoicePaid({{ $invoice->getKey() }})"
                                    wire:confirm="Mark as paid? Paid amount will be set to {{ \App\Support\Money::format($invoice->sum_inc_vat, 2, $invoice->currencyCode()) }}."
                                    class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    title="Mark as paid"
                                >
                                    Mark paid
                                </button>
                            @endif
                        </td>
                        <td class="inv-td inv-td--pay">
                            @php
                                $outstandingPay = $invoice->outstandingAmount();
                                $rowSelected = in_array((string) $invoice->getKey(), array_map('strval', $this->selectedInvoiceIds), true);
                            @endphp
                            @if ($outstandingPay >= 0.01)
                                <input
                                    type="number"
                                    min="0.01"
                                    max="{{ $outstandingPay }}"
                                    step="0.01"
                                    wire:model.blur="paymentAmounts.{{ $invoice->getKey() }}"
                                    {{ $rowSelected ? '' : 'disabled' }}
                                    class="inv-pay-input"
                                    title="SEPA amount (max {{ number_format($outstandingPay, 2, '.', '') }})"
                                    placeholder="{{ number_format($outstandingPay, 2, '.', '') }}"
                                />
                            @else
                                <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="inv-td bs-invoice-cell">
                            @php
                                $linkedPayments = $invoice->linkedBankStatementTransactions();
                                $suggestedPayment = $invoice->relationLoaded('suggestedBankPayment')
                                    ? $invoice->getRelation('suggestedBankPayment')
                                    : null;
                                $salesOffsets = collect();
                                $purchaseOffsets = collect();
                                if (\Illuminate\Support\Facades\Schema::hasTable('invoice_offset_links')) {
                                    $salesOffsets = $invoice->relationLoaded('salesOffsetLinks')
                                        ? $invoice->salesOffsetLinks
                                        : $invoice->salesOffsetLinks()->with('purchaseInvoice')->get();
                                    $purchaseOffsets = $invoice->relationLoaded('purchaseOffsetLinks')
                                        ? $invoice->purchaseOffsetLinks
                                        : $invoice->purchaseOffsetLinks()->with('salesInvoice')->get();
                                }
                            @endphp
                            <div class="bs-invoice-linked">
                                @if ($linkedPayments->isNotEmpty() || $salesOffsets->isNotEmpty() || $purchaseOffsets->isNotEmpty())
                                    <div class="flex flex-col gap-1">
                                        @foreach ($linkedPayments as $payment)
                                            @php
                                                $paymentLabel = trim(implode(' · ', array_filter([
                                                    optional($payment->booking_date)->format('Y-m-d'),
                                                    \App\Support\Money::format(abs((float) $payment->amount), 2, \App\Models\Currency::normalize($payment->currency ?? 'EUR')),
                                                ])));
                                                $paymentForeignWarning = $payment->foreignAccountWarningMessage();
                                            @endphp
                                            <div class="flex items-center gap-2">
                                                <div
                                                    class="bs-invoice-link bs-invoice-link--static"
                                                    title="{{ $paymentForeignWarning ?: ($payment->counterpart_name ?: 'Bank payment') }}"
                                                >
                                                    <x-heroicon-o-banknotes class="bs-invoice-link__icon" />
                                                    <span>
                                                        {{ $paymentLabel !== '' ? $paymentLabel : '#'.$payment->getKey() }}
                                                    </span>
                                                    @if ($paymentForeignWarning)
                                                        <span class="ms-1 text-[10px] font-semibold uppercase text-amber-700 dark:text-amber-300">Not My Co.</span>
                                                    @endif
                                                </div>
                                                <button
                                                    type="button"
                                                    wire:click="unlinkBankPayment({{ $invoice->getKey() }}, {{ $payment->getKey() }})"
                                                    wire:confirm="Unlink this bank payment from the invoice?"
                                                    class="bs-invoice-quiet"
                                                >
                                                    Unlink
                                                </button>
                                            </div>
                                        @endforeach
                                        @foreach ($salesOffsets as $offset)
                                            @php
                                                $purchase = $offset->purchaseInvoice;
                                                $offsetLabel = trim(implode(' · ', array_filter([
                                                    $offset->operation_ref,
                                                    $purchase?->invoice_number ?: ('#'.$offset->purchase_invoice_id),
                                                    \App\Support\Money::format((float) $offset->amount),
                                                ])));
                                            @endphp
                                            <div class="bs-invoice-link bs-invoice-link--static" title="Offset / užskaita vs purchase {{ $purchase?->invoice_number }}">
                                                <x-heroicon-o-arrows-right-left class="bs-invoice-link__icon" />
                                                <span>{{ $offsetLabel }}</span>
                                            </div>
                                        @endforeach
                                        @foreach ($purchaseOffsets as $offset)
                                            @php
                                                $sales = $offset->salesInvoice;
                                                $offsetLabel = trim(implode(' · ', array_filter([
                                                    $offset->operation_ref,
                                                    $sales?->invoice_number ?: ('#'.$offset->sales_invoice_id),
                                                    \App\Support\Money::format((float) $offset->amount),
                                                ])));
                                            @endphp
                                            <div class="bs-invoice-link bs-invoice-link--static" title="Offset / užskaita vs sales {{ $sales?->invoice_number }}">
                                                <x-heroicon-o-arrows-right-left class="bs-invoice-link__icon" />
                                                <span>{{ $offsetLabel }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                @elseif ($suggestedPayment)
                                    @php
                                        $suggestedLabel = trim(implode(' · ', array_filter([
                                            optional($suggestedPayment->booking_date)->format('Y-m-d'),
                                            \App\Support\Money::format(abs((float) $suggestedPayment->amount), 2, \App\Models\Currency::normalize($suggestedPayment->currency ?? 'EUR')),
                                            $suggestedPayment->counterpart_name,
                                        ])));
                                    @endphp
                                    <div class="flex flex-col items-start gap-1">
                                        <div class="bs-invoice-link bs-invoice-link--static" title="{{ $suggestedLabel }}">
                                            <x-heroicon-o-sparkles class="bs-invoice-link__icon" />
                                            <span>{{ $suggestedLabel !== '' ? $suggestedLabel : 'Suggested payment' }}</span>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-1">
                                            <button
                                                type="button"
                                                wire:click="confirmSuggestedBankPayment({{ $invoice->getKey() }})"
                                                class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                            >
                                                Confirm
                                            </button>
                                            <button
                                                type="button"
                                                wire:click="mountAction('linkBankPayment', { invoiceId: {{ $invoice->getKey() }} })"
                                                class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-gray-600 transition hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800"
                                            >
                                                Other…
                                            </button>
                                        </div>
                                    </div>
                                @endif
                                @if (! $invoice->isFullyPaid() && $linkedPayments->isEmpty() && $salesOffsets->isEmpty() && $purchaseOffsets->isEmpty() && ! $suggestedPayment)
                                    <button
                                        type="button"
                                        wire:click="mountAction('linkBankPayment', { invoiceId: {{ $invoice->getKey() }} })"
                                        class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        Link
                                    </button>
                                @elseif (! $invoice->isFullyPaid() && ($linkedPayments->isNotEmpty() || $salesOffsets->isNotEmpty() || $purchaseOffsets->isNotEmpty()))
                                    <button
                                        type="button"
                                        wire:click="mountAction('linkBankPayment', { invoiceId: {{ $invoice->getKey() }} })"
                                        class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        Link another
                                    </button>
                                @elseif ($invoice->isFullyPaid() && $linkedPayments->isEmpty() && $salesOffsets->isEmpty() && $purchaseOffsets->isEmpty() && ! $suggestedPayment)
                                    <button
                                        type="button"
                                        wire:click="mountAction('linkBankPayment', { invoiceId: {{ $invoice->getKey() }} })"
                                        class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        Link
                                    </button>
                                @endif
                            </div>
                        </td>
                        <td class="inv-td">
                            @include('filament.admin.pages.partials.invoice-category-select', [
                                'invoice' => $invoice,
                                'categoryGroups' => $categoryGroups,
                            ])
                        </td>
                        <td class="inv-td inv-td--comment">
                            <div
                                wire:key="inv-comment-{{ $invoice->getKey() }}"
                                class="bs-inline-edit"
                                x-data="{
                                    editing: false,
                                    saving: false,
                                    value: @js($invoice->comment),
                                    draft: '',
                                    start() {
                                        this.draft = this.value ?? '';
                                        this.editing = true;
                                        this.$nextTick(() => this.$refs.input?.focus());
                                    },
                                    cancel() {
                                        this.editing = false;
                                        this.saving = false;
                                    },
                                    async save() {
                                        const next = (this.draft ?? '').trim();
                                        const current = (this.value ?? '').trim();
                                        if (next === current) {
                                            this.editing = false;
                                            return;
                                        }
                                        this.saving = true;
                                        try {
                                            await $wire.updateComment({{ $invoice->getKey() }}, next === '' ? null : next);
                                            this.value = next === '' ? null : next;
                                            this.editing = false;
                                        } finally {
                                            this.saving = false;
                                        }
                                    }
                                }"
                            >
                                <button
                                    type="button"
                                    x-show="! editing"
                                    @click="start()"
                                    class="bs-inline-edit__trigger text-left"
                                    title="{{ filled($invoice->comment) ? 'Edit comment' : 'Add comment' }}"
                                >
                                    <span x-show="value" x-text="value" class="bs-inline-edit__text inv-clamp" :title="value || ''"></span>
                                    <span x-show="! value" class="bs-inline-edit__placeholder">Add comment</span>
                                </button>
                                <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                    <textarea
                                        x-ref="input"
                                        x-model="draft"
                                        rows="2"
                                        maxlength="1000"
                                        class="bs-inline-edit__textarea"
                                        @keydown.ctrl.enter.prevent="save()"
                                        @keydown.meta.enter.prevent="save()"
                                        @keydown.escape.prevent="cancel()"
                                    ></textarea>
                                    <div class="bs-inline-edit__actions">
                                        <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                        <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td class="inv-td">
                            @php
                                $packingSlips = $invoice->packingSlipDocuments();
                                $requiresPackingSlip = $invoice->requiresPackingSlipDocument();
                                $missingPackingSlip = $requiresPackingSlip && $packingSlips === [];
                            @endphp
                            <div class="flex flex-col items-start gap-1 min-w-0">
                                <div
                                    wire:key="inv-packing-code-{{ $invoice->getKey() }}"
                                    class="bs-inline-edit w-full"
                                    x-data="{
                                        editing: false,
                                        saving: false,
                                        value: @js($invoice->packingSlipCode()),
                                        draft: '',
                                        start() {
                                            this.draft = this.value ?? '';
                                            this.editing = true;
                                            this.$nextTick(() => this.$refs.input?.focus());
                                        },
                                        cancel() {
                                            this.editing = false;
                                            this.saving = false;
                                        },
                                        async save() {
                                            const next = (this.draft ?? '').trim();
                                            const current = (this.value ?? '').trim();
                                            if (next === current) {
                                                this.editing = false;
                                                return;
                                            }
                                            this.saving = true;
                                            try {
                                                await $wire.updatePackingSlipCode({{ $invoice->getKey() }}, next === '' ? null : next);
                                                this.value = next === '' ? null : next;
                                                this.editing = false;
                                            } finally {
                                                this.saving = false;
                                            }
                                        }
                                    }"
                                >
                                    <button
                                        type="button"
                                        x-show="! editing"
                                        @dblclick.prevent="start()"
                                        class="bs-inline-edit__trigger text-left"
                                        title="Važtaraščio/pakavimo lapo kodas — double-click to edit"
                                    >
                                        <span x-show="value" x-text="value" class="bs-inline-edit__text inv-clamp font-medium tabular-nums" :title="value || ''"></span>
                                        <span x-show="! value" class="bs-inline-edit__placeholder">Code…</span>
                                    </button>
                                    <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                        <input
                                            type="text"
                                            x-ref="input"
                                            x-model="draft"
                                            maxlength="120"
                                            class="bs-inline-edit__input w-36"
                                            @keydown.enter.prevent="save()"
                                            @keydown.escape.prevent="cancel()"
                                        />
                                        <div class="bs-inline-edit__actions">
                                            <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                            <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                        </div>
                                    </div>
                                </div>

                                @if ($packingSlips === [])
                                    @if ($missingPackingSlip)
                                        <span
                                            class="inline-flex items-center gap-1 rounded-md bg-amber-50 px-1.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                                            title="Outgoing goods invoice — packing slip missing"
                                        >
                                            <x-heroicon-o-exclamation-triangle class="h-3.5 w-3.5" />
                                            Missing
                                        </span>
                                    @endif
                                    <button
                                        type="button"
                                        wire:click="mountAction('uploadPackingSlipDocuments', { invoiceId: {{ $invoice->getKey() }} })"
                                        title="{{ $requiresPackingSlip ? 'Upload packing slip to SharePoint' : 'Add packing slip' }}"
                                        class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        {{ $requiresPackingSlip ? 'Add packing' : 'Add' }}
                                    </button>
                                @else
                                    @if ($requiresPackingSlip)
                                        <span class="inline-flex items-center gap-1 text-xs font-medium text-success-700 dark:text-success-400" title="Packing slip attached">
                                            <x-heroicon-o-check-circle class="h-3.5 w-3.5" />
                                            Packing
                                        </span>
                                    @endif
                                    @foreach ($packingSlips as $file)
                                        @php
                                            $label = $invoice->additionalDocumentLabel($file);
                                            $url = $invoice->additionalDocumentUrl($file);
                                        @endphp
                                        <div class="min-w-0">
                                            @if ($url)
                                                <a href="{{ $url }}" target="_blank" rel="noopener" class="inv-clamp block text-primary-600 hover:underline dark:text-primary-400" title="{{ $label }}">
                                                    {{ $label }}
                                                </a>
                                            @else
                                                <span class="inv-clamp block" title="{{ $label }}">{{ $label }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                    <button
                                        type="button"
                                        wire:click="mountAction('uploadPackingSlipDocuments', { invoiceId: {{ $invoice->getKey() }} })"
                                        title="Add more packing slips / edit code"
                                        class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        Add more
                                    </button>
                                @endif
                            </div>
                        </td>
                        <td class="inv-td">
                            @php
                                $additionalDocuments = $invoice->additionalDocuments();
                                $isHistory = $invoice->isHistoricalRecord();
                                $requiresCmr = $invoice->requiresCmrDocument();
                                $missingCmr = $requiresCmr && $additionalDocuments === [];
                            @endphp
                            <div class="flex flex-col items-start gap-1 min-w-0">
                                <button
                                    type="button"
                                    wire:click="toggleInvoiceHistory({{ $invoice->getKey() }})"
                                    title="{{ $isHistory ? 'Marked as history — CMR not required. Click to undo.' : 'Mark as history — CMR will not be required' }}"
                                    @class([
                                        'inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-medium transition',
                                        'bg-slate-700 text-white dark:bg-slate-200 dark:text-slate-900' => $isHistory,
                                        'bg-slate-100 text-slate-600 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:hover:bg-slate-700' => ! $isHistory,
                                    ])
                                >
                                    @if ($isHistory)
                                        <x-heroicon-o-check class="h-3.5 w-3.5" />
                                    @endif
                                    History
                                </button>

                                @if ($isHistory)
                                    <span class="text-[11px] text-slate-500 dark:text-slate-400">No CMR needed</span>
                                @elseif ($additionalDocuments === [])
                                    @if ($missingCmr)
                                        <span
                                            class="inline-flex items-center gap-1 rounded-md bg-amber-50 px-1.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
                                            title="Export sale — CMR missing"
                                        >
                                            <x-heroicon-o-exclamation-triangle class="h-3.5 w-3.5" />
                                            Missing
                                        </span>
                                    @endif
                                    <button
                                        type="button"
                                        wire:click="mountAction('uploadAdditionalDocuments', { invoiceId: {{ $invoice->getKey() }} })"
                                        title="{{ $requiresCmr ? 'Upload CMR to SharePoint' : 'Add additional documents' }}"
                                        class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        {{ $requiresCmr ? 'Add CMR' : 'Add' }}
                                    </button>
                                @else
                                    @if ($requiresCmr)
                                        <span class="inline-flex items-center gap-1 text-xs font-medium text-success-700 dark:text-success-400" title="CMR attached">
                                            <x-heroicon-o-check-circle class="h-3.5 w-3.5" />
                                            CMR
                                        </span>
                                    @endif
                                    @foreach ($additionalDocuments as $file)
                                        @php
                                            $label = $invoice->additionalDocumentLabel($file);
                                            $url = $invoice->additionalDocumentUrl($file);
                                        @endphp
                                        <div class="min-w-0">
                                            @if ($url)
                                                <a href="{{ $url }}" target="_blank" rel="noopener" class="inv-clamp block text-primary-600 hover:underline dark:text-primary-400" title="{{ $label }}">
                                                    {{ $label }}
                                                </a>
                                            @else
                                                <span class="inv-clamp block" title="{{ $label }}">{{ $label }}</span>
                                            @endif
                                        </div>
                                    @endforeach
                                    <button
                                        type="button"
                                        wire:click="mountAction('uploadAdditionalDocuments', { invoiceId: {{ $invoice->getKey() }} })"
                                        title="{{ $requiresCmr ? 'Add more CMR / documents' : 'Add additional documents' }}"
                                        class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        Add more
                                    </button>
                                @endif
                            </div>
                        </td>
                        <td class="inv-td inv-td--actions">
                            <div class="flex flex-nowrap items-center gap-0.5">
                                @php
                                    $ltPdfUrl = $invoice->canOpenLanguagePdf()
                                        ? $invoice->displayFileUrl('lt')
                                        : $invoice->languagePdfUrl('lt');
                                    $enPdfUrl = $invoice->canOpenLanguagePdf()
                                        ? $invoice->displayFileUrl('en')
                                        : $invoice->languagePdfUrl('en');
                                    $primaryPdfUrl = $invoice->displayFileUrl();
                                @endphp
                                @if ($ltPdfUrl && $enPdfUrl && $invoice->canOpenLanguagePdf())
                                    <span class="inline-flex flex-nowrap items-center gap-0.5">
                                        <a
                                            href="{{ $ltPdfUrl }}"
                                            target="_blank"
                                            rel="noopener"
                                            title="Open Lithuanian invoice PDF"
                                            class="inline-flex items-center rounded-md px-1.5 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                        >
                                            LT
                                        </a>
                                        <span class="text-xs text-gray-400">/</span>
                                        <a
                                            href="{{ $enPdfUrl }}"
                                            target="_blank"
                                            rel="noopener"
                                            title="Open English invoice PDF"
                                            class="inline-flex items-center rounded-md px-1.5 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                        >
                                            EN
                                        </a>
                                    </span>
                                @elseif ($ltPdfUrl || $enPdfUrl)
                                    <a
                                        href="{{ $ltPdfUrl ?? $enPdfUrl }}"
                                        target="_blank"
                                        rel="noopener"
                                        title="Open invoice PDF on SharePoint"
                                        class="inline-flex items-center rounded-md px-1.5 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        {{ $ltPdfUrl ? 'LT' : 'EN' }}
                                    </a>
                                @elseif ($primaryPdfUrl)
                                    <a
                                        href="{{ $primaryPdfUrl }}"
                                        target="_blank"
                                        rel="noopener"
                                        title="Open invoice PDF on SharePoint"
                                        class="inline-flex items-center gap-1 rounded-md px-1.5 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
                                    >
                                        <x-heroicon-o-document-text class="h-4 w-4" />
                                        PDF
                                    </a>
                                @endif

                                <button
                                    type="button"
                                    wire:click="mountAction('invoiceQuickView', { invoiceId: {{ $invoice->getKey() }} })"
                                    title="Quick view"
                                    class="inline-flex items-center rounded-md p-1.5 text-gray-500 transition hover:bg-gray-100 hover:text-primary-600 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-primary-400"
                                >
                                    <x-heroicon-o-eye class="h-4 w-4" />
                                </button>

                                <button
                                    type="button"
                                    wire:click="mountAction('invoiceDetails', { invoiceId: {{ $invoice->getKey() }} })"
                                    title="Edit invoice"
                                    class="inline-flex items-center rounded-md p-1.5 text-gray-500 transition hover:bg-gray-100 hover:text-primary-600 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-primary-400"
                                >
                                    <x-heroicon-o-pencil-square class="h-4 w-4" />
                                </button>

                                <button
                                    type="button"
                                    wire:click="mountAction('sendInvoiceEmail', { invoiceId: {{ $invoice->getKey() }} })"
                                    title="Send email"
                                    class="inline-flex items-center rounded-md p-1.5 text-gray-500 transition hover:bg-gray-100 hover:text-primary-600 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-primary-400"
                                >
                                    <x-heroicon-o-paper-airplane class="h-4 w-4" />
                                </button>

                                @if ($invoice->order_id || $invoice->hasManualSalesLines() || filled($invoice->invoice_series_id))
                                    <button
                                        type="button"
                                        wire:click="regeneratePdf({{ $invoice->getKey() }})"
                                        wire:loading.attr="disabled"
                                        wire:target="regeneratePdf({{ $invoice->getKey() }})"
                                        title="Regenerate PDF"
                                        class="inline-flex items-center rounded-md p-1.5 text-gray-500 transition hover:bg-gray-100 hover:text-primary-600 disabled:opacity-50 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-primary-400"
                                    >
                                        <x-heroicon-o-arrow-path
                                            wire:loading.remove
                                            wire:target="regeneratePdf({{ $invoice->getKey() }})"
                                            class="h-4 w-4"
                                        />
                                        <x-heroicon-o-arrow-path
                                            wire:loading
                                            wire:target="regeneratePdf({{ $invoice->getKey() }})"
                                            class="h-4 w-4 animate-spin"
                                        />
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
                @endif
            </tbody>
        </table>
    </div>

    @php
        $summary = $this->summary();
    @endphp
    @include('filament.admin.components.report-stat-summary', [
        'title' => 'Invoice summary',
        'description' => $this->hasActiveInvoiceFilters()
            ? 'Totals for the filtered invoice list.'
            : 'Totals for all invoices.',
        'footer' => number_format($summary['count']).' invoice(s)',
        'stats' => [
            [
                'label' => 'Invoices',
                'value' => number_format($summary['count']),
                'hint' => 'In current list',
                'emphasis' => true,
            ],
            [
                'label' => 'Income (no VAT)',
                'value' => '+'.\App\Support\Money::format($summary['income_sum']),
                'tone' => 'income',
            ],
            [
                'label' => 'Expense (no VAT)',
                'value' => '−'.\App\Support\Money::format($summary['expense_sum']),
                'tone' => 'expense',
            ],
            [
                'label' => 'Sum (no VAT)',
                'value' => \App\Support\Money::format($summary['sum_without_vat']),
            ],
            [
                'label' => 'PVM',
                'value' => \App\Support\Money::format($summary['vat']),
            ],
            [
                'label' => 'Sum (total)',
                'value' => \App\Support\Money::format($summary['sum_inc_vat']),
            ],
            [
                'label' => 'Paid amount',
                'value' => \App\Support\Money::format($summary['paid_amount']),
            ],
            [
                'label' => 'Outstanding',
                'value' => \App\Support\Money::format($summary['outstanding']),
                'hint' => 'Left to pay',
            ],
            [
                'label' => 'Missing CMR',
                'value' => number_format($summary['missing_cmr'] ?? 0),
                'hint' => 'Export sales without CMR',
                'tone' => ($summary['missing_cmr'] ?? 0) > 0 ? 'expense' : null,
            ],
        ],
        'class' => 'mt-6',
    ])
    </div>
</x-filament-panels::page>
