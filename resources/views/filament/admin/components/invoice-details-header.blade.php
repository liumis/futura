@php
    use App\Support\Money;

    $currency = $currency ?? Money::currency();
    $fileUrl = $fileUrl ?? null;
    $ltFileUrl = $ltFileUrl ?? null;
    $enFileUrl = $enFileUrl ?? null;
    $orderEditUrl = $orderEditUrl ?? null;
    $editable = (bool) ($editable ?? false);
    $invoiceId = isset($invoiceId) ? (int) $invoiceId : 0;
    $currencyOptions = is_array($currencyOptions ?? null) ? $currencyOptions : [];
@endphp

<div class="invoice-edit-preview">
    @if (filled($ltFileUrl) || filled($enFileUrl) || filled($fileUrl) || filled($orderEditUrl))
        <div class="mb-3 flex flex-wrap items-center gap-2">
            @if (filled($ltFileUrl) || filled($enFileUrl))
                @if (filled($ltFileUrl))
                    <a
                        href="{{ $ltFileUrl }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        title="Lithuanian invoice PDF"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-2.5 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-primary-500"
                    >LT</a>
                @endif
                @if (filled($enFileUrl))
                    <a
                        href="{{ $enFileUrl }}"
                        target="_blank"
                        rel="noopener noreferrer"
                        title="English invoice PDF"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-2.5 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-primary-500"
                    >EN</a>
                @endif
            @elseif (filled($fileUrl))
                <a
                    href="{{ $fileUrl }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-2.5 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-primary-500"
                >
                    <x-heroicon-m-document-text class="h-3.5 w-3.5" />
                    Open file
                </a>
            @endif
            @if (filled($orderEditUrl))
                <a
                    href="{{ $orderEditUrl }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs font-medium text-gray-700 shadow-sm transition hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                >
                    <x-heroicon-m-shopping-bag class="h-3.5 w-3.5" />
                    Open order
                </a>
            @endif
        </div>
    @endif

    <div class="invoice-edit-preview__parties">
        <div class="invoice-edit-preview__party">
            <p class="invoice-edit-preview__eyebrow">Issuer</p>
            <h3 class="invoice-edit-preview__name">{{ $issuer['name'] ?: '—' }}</h3>
            <div class="invoice-edit-preview__meta">
                @if (filled($issuer['companyId']))
                    <span>Company {{ $issuer['companyId'] }}</span>
                @endif
                @if (filled($issuer['vat']))
                    <span>VAT {{ $issuer['vat'] }}</span>
                @endif
                @if (filled($issuer['address']))
                    <span>{{ $issuer['address'] }}</span>
                @endif
                @if (filled($issuer['email']))
                    <span>{{ $issuer['email'] }}</span>
                @endif
                @if (filled($issuer['phone']))
                    <span>{{ $issuer['phone'] }}</span>
                @endif
            </div>
        </div>

        <div class="invoice-edit-preview__party invoice-edit-preview__party--accent">
            <p class="invoice-edit-preview__eyebrow">Customer</p>
            <h3 class="invoice-edit-preview__name">{{ $customer['name'] ?: '—' }}</h3>
            <div class="invoice-edit-preview__meta">
                @if (filled($customer['companyName']) && $customer['companyName'] !== $customer['name'])
                    <span>{{ $customer['companyName'] }}</span>
                @endif
                @if (filled($customer['companyId']))
                    <span>Company {{ $customer['companyId'] }}</span>
                @endif
                @if (filled($customer['vat']))
                    <span>VAT {{ $customer['vat'] }}</span>
                @endif
                @if (filled($customer['address']))
                    <span>{{ $customer['address'] }}</span>
                @endif
                @if (filled($customer['email']))
                    <span>{{ $customer['email'] }}</span>
                @endif
                @if (filled($customer['phone']))
                    <span>{{ $customer['phone'] }}</span>
                @endif
            </div>
        </div>
    </div>

    <div class="invoice-edit-preview__facts">
        <div class="invoice-edit-preview__fact">
            <span class="invoice-edit-preview__eyebrow">Invoice no</span>
            <strong>{{ $invoiceNumber ?: '—' }}</strong>
        </div>
        <div class="invoice-edit-preview__fact">
            <span class="invoice-edit-preview__eyebrow">Date</span>
            @if ($editable && $invoiceId > 0)
                <div
                    class="bs-inline-edit"
                    x-data="{
                        editing: false,
                        saving: false,
                        value: @js($invoiceDate ?: ''),
                        draft: '',
                        start() {
                            this.draft = this.value || '';
                            this.editing = true;
                            this.$nextTick(() => this.$refs.input?.focus());
                        },
                        cancel() { this.editing = false; this.saving = false; },
                        async save() {
                            this.saving = true;
                            try {
                                const ok = await $wire.updateInvoiceDate({{ $invoiceId }}, this.draft || null);
                                if (! ok) return;
                                this.value = this.draft;
                                this.editing = false;
                            } finally { this.saving = false; }
                        }
                    }"
                >
                    <button type="button" x-show="! editing" @dblclick.prevent="start()" class="bs-inline-edit__trigger text-left" title="Double-click to edit date">
                        <strong class="bs-inline-edit__text" x-text="value || '—'"></strong>
                    </button>
                    <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                        <input type="date" x-ref="input" x-model="draft" class="bs-inline-edit__input" @keydown.enter.prevent="save()" @keydown.escape.prevent="cancel()" />
                        <div class="bs-inline-edit__actions">
                            <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                            <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                        </div>
                    </div>
                </div>
            @else
                <strong>{{ $invoiceDate ?: '—' }}</strong>
            @endif
        </div>
        <div class="invoice-edit-preview__fact">
            <span class="invoice-edit-preview__eyebrow">Currency</span>
            @if ($editable && $invoiceId > 0)
                <div
                    class="bs-inline-edit"
                    x-data="{
                        editing: false,
                        saving: false,
                        value: @js($currency),
                        draft: '',
                        options: @js($currencyOptions),
                        start() {
                            this.draft = this.value || 'EUR';
                            this.editing = true;
                            this.$nextTick(() => this.$refs.input?.focus());
                        },
                        cancel() { this.editing = false; this.saving = false; },
                        async save() {
                            this.saving = true;
                            try {
                                const ok = await $wire.updateInvoiceCurrency({{ $invoiceId }}, this.draft);
                                if (! ok) return;
                                this.value = this.draft;
                                this.editing = false;
                            } finally { this.saving = false; }
                        }
                    }"
                >
                    <button type="button" x-show="! editing" @dblclick.prevent="start()" class="bs-inline-edit__trigger text-left" title="Double-click to edit currency">
                        <strong class="bs-inline-edit__text" x-text="value || '—'"></strong>
                    </button>
                    <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                        <select x-ref="input" x-model="draft" class="bs-inline-edit__input w-36" @keydown.enter.prevent="save()" @keydown.escape.prevent="cancel()">
                            <template x-for="(label, code) in options" :key="code">
                                <option :value="code" x-text="label"></option>
                            </template>
                        </select>
                        <div class="bs-inline-edit__actions">
                            <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                            <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                        </div>
                    </div>
                </div>
            @else
                <strong>{{ $currency }}</strong>
            @endif
        </div>
        @if (filled($orderNumber))
            <div class="invoice-edit-preview__fact">
                <span class="invoice-edit-preview__eyebrow">Order</span>
                <strong>#{{ $orderNumber }}</strong>
            </div>
        @endif
        <div class="invoice-edit-preview__fact invoice-edit-preview__fact--total">
            <span class="invoice-edit-preview__eyebrow">Total</span>
            <strong>{{ Money::format($sumIncVat, 2, $currency) }}</strong>
        </div>
    </div>

    @if (count($lines) > 0)
        <div class="invoice-edit-preview__lines">
            <table>
                <thead>
                    <tr>
                        <th>Collection</th>
                        <th>Color</th>
                        <th>Product code</th>
                        <th>Size</th>
                        <th class="is-num">Qty</th>
                        <th class="is-num">Unit</th>
                        <th class="is-num">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $index => $line)
                        @php
                            $lineEditable = $editable && $invoiceId > 0 && ($line['editable'] ?? false);
                            $productId = (int) ($line['product_id'] ?? 0);
                        @endphp
                        <tr>
                            <td>
                                @if ($lineEditable)
                                    <div
                                        class="bs-inline-edit"
                                        x-data="{
                                            editing: false,
                                            saving: false,
                                            value: @js($line['edit_collection'] ?? $line['collection'] ?? ''),
                                            draft: '',
                                            start() { this.draft = this.value; this.editing = true; this.$nextTick(() => this.$refs.input?.focus()); },
                                            cancel() { this.editing = false; this.saving = false; },
                                            async save() {
                                                this.saving = true;
                                                try {
                                                    const ok = await $wire.updateInvoiceLineField({{ $invoiceId }}, {{ $productId }}, 'collection', this.draft);
                                                    if (! ok) return;
                                                    this.value = this.draft;
                                                    this.editing = false;
                                                } finally { this.saving = false; }
                                            }
                                        }"
                                    >
                                        <button type="button" x-show="! editing" @dblclick.prevent="start()" class="bs-inline-edit__trigger text-left" title="Double-click to edit collection">
                                            <span class="bs-inline-edit__text" x-text="value || '—'"></span>
                                        </button>
                                        <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                            <input type="text" x-ref="input" x-model="draft" class="bs-inline-edit__input w-36" @keydown.enter.prevent="save()" @keydown.escape.prevent="cancel()" />
                                            <div class="bs-inline-edit__actions">
                                                <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                                <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                            </div>
                                        </div>
                                    </div>
                                @else
                                    {{ $line['collection'] }}
                                @endif
                            </td>
                            <td>
                                @if ($lineEditable)
                                    <div
                                        class="bs-inline-edit"
                                        x-data="{
                                            editing: false,
                                            saving: false,
                                            value: @js($line['edit_color'] ?? ''),
                                            display: @js($line['color'] ?? ''),
                                            draft: '',
                                            start() { this.draft = this.value; this.editing = true; this.$nextTick(() => this.$refs.input?.focus()); },
                                            cancel() { this.editing = false; this.saving = false; },
                                            async save() {
                                                this.saving = true;
                                                try {
                                                    const ok = await $wire.updateInvoiceLineField({{ $invoiceId }}, {{ $productId }}, 'color', this.draft);
                                                    if (! ok) return;
                                                    this.value = this.draft;
                                                    this.display = this.draft;
                                                    this.editing = false;
                                                } finally { this.saving = false; }
                                            }
                                        }"
                                    >
                                        <button type="button" x-show="! editing" @dblclick.prevent="start()" class="bs-inline-edit__trigger text-left" title="Double-click to edit color">
                                            <span class="bs-inline-edit__text" x-text="display || '—'"></span>
                                        </button>
                                        <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                            <input type="text" x-ref="input" x-model="draft" class="bs-inline-edit__input w-36" @keydown.enter.prevent="save()" @keydown.escape.prevent="cancel()" />
                                            <div class="bs-inline-edit__actions">
                                                <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                                <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                            </div>
                                        </div>
                                    </div>
                                @else
                                    {{ $line['color'] }}
                                @endif
                            </td>
                            <td>
                                @if ($lineEditable)
                                    <div
                                        class="bs-inline-edit"
                                        x-data="{
                                            editing: false,
                                            saving: false,
                                            value: @js($line['edit_product_code'] ?? $line['product_code'] ?? ''),
                                            draft: '',
                                            start() { this.draft = this.value; this.editing = true; this.$nextTick(() => this.$refs.input?.focus()); },
                                            cancel() { this.editing = false; this.saving = false; },
                                            async save() {
                                                this.saving = true;
                                                try {
                                                    const ok = await $wire.updateInvoiceLineField({{ $invoiceId }}, {{ $productId }}, 'product_code', this.draft);
                                                    if (! ok) return;
                                                    this.value = this.draft;
                                                    this.editing = false;
                                                } finally { this.saving = false; }
                                            }
                                        }"
                                    >
                                        <button type="button" x-show="! editing" @dblclick.prevent="start()" class="bs-inline-edit__trigger text-left" title="Double-click to edit product code">
                                            <span class="bs-inline-edit__text" x-text="value || '—'"></span>
                                        </button>
                                        <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                                            <input type="text" x-ref="input" x-model="draft" class="bs-inline-edit__input w-36" @keydown.enter.prevent="save()" @keydown.escape.prevent="cancel()" />
                                            <div class="bs-inline-edit__actions">
                                                <button type="button" class="bs-inline-edit__save" @click="save()" :disabled="saving">Save</button>
                                                <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
                                            </div>
                                        </div>
                                    </div>
                                @else
                                    {{ $line['product_code'] }}
                                @endif
                            </td>
                            <td>{{ $line['size'] }}</td>
                            <td class="is-num">{{ $line['amount'] }}</td>
                            <td class="is-num">{{ Money::format($line['unit_price'], 2, $currency) }}</td>
                            <td class="is-num">{{ Money::format($line['line_total'], 2, $currency) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="invoice-edit-preview__totals">
        <table>
            <tbody>
                @if ($hasOrderTotals)
                    <tr>
                        <td>Subtotal</td>
                        <td class="is-num">{{ Money::format($subtotal, 2, $currency) }}</td>
                    </tr>
                    <tr>
                        <td>Delivery</td>
                        <td class="is-num">{{ Money::format($shipping, 2, $currency) }}</td>
                    </tr>
                @endif
                <tr>
                    <td>Sum without VAT</td>
                    <td class="is-num">{{ Money::format($sumWithoutVat, 2, $currency) }}</td>
                </tr>
                <tr>
                    <td>VAT</td>
                    <td class="is-num">{{ Money::format($vat, 2, $currency) }}</td>
                </tr>
                <tr class="is-grand">
                    <td>Total to pay</td>
                    <td class="is-num">{{ Money::format($sumIncVat, 2, $currency) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>
