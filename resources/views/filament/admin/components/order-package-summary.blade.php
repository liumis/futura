@php
    $maxRollsPerPallet = \App\Services\OrderPackageCalculator::MAX_ROLLS_PER_PALLET;
    $itemsOnEuroaluse = (int) (\App\Models\ShippingSetting::defaultProvider()->items_on_euroaluse ?? 0);
@endphp
<div
    wire:ignore
    x-data="{
        packageProfiles: @js($packageProfiles),
        productPackageIds: @js($productPackageIds ?? []),
        resolvePackageFromProducts: @js($resolvePackageFromProducts ?? false),
        customerView: @js((bool) ($customerView ?? false)),
        maxRollsPerPallet: {{ (int) $maxRollsPerPallet }},
        itemsOnEuroaluse: {{ max(0, $itemsOnEuroaluse) }},
        packageCount: 0,
        paletteCount: 0,
        autoPaletteCount: 0,
        recommendedPaletteCount: 0,
        itemsOnPalette: 0,
        isManualPalette: false,
        overloadWarning: '',
        amountsFingerprint: '',
        draftPalette: '',
        totals: {
            totalWeight: 0,
            plastic: 0,
            cardboardI: 0,
            cardboardII: 0,
            wood: 0,
        },
        formatKg(value) {
            return Number(value || 0).toLocaleString('en-US', {
                minimumFractionDigits: 3,
                maximumFractionDigits: 3,
            }) + ' kg';
        },
        ordinal(n) {
            const mod100 = n % 100;
            if (mod100 >= 11 && mod100 <= 13) {
                return n + 'th';
            }
            switch (n % 10) {
                case 1: return n + 'st';
                case 2: return n + 'nd';
                case 3: return n + 'rd';
                default: return n + 'th';
            }
        },
        collectAmounts() {
            const amounts = { ...($wire.get('data.order_amounts') ?? $wire.data?.order_amounts ?? {}) };

            document.querySelectorAll('[data-order-amount-input]').forEach((input) => {
                const productId = input.dataset.orderAmountInput;

                if (productId) {
                    amounts[productId] = input.value;
                }
            });

            return amounts;
        },
        amountsKey(amounts) {
            return Object.keys(amounts)
                .sort()
                .map((id) => id + ':' + String(parseInt(amounts[id] || 0, 10) || 0))
                .join('|');
        },
        totalItems() {
            return Object.values(this.collectAmounts()).reduce((sum, amount) => {
                const qty = parseInt(amount || 0, 10);

                if (! Number.isFinite(qty) || qty <= 0) {
                    return sum;
                }

                return sum + qty;
            }, 0);
        },
        selectedPackage() {
            const amounts = this.collectAmounts();
            const resolveFromProducts = this.resolvePackageFromProducts;
            const productPackageIds = this.productPackageIds;
            let id = $wire.get('data.package_id') ?? $wire.data?.package_id ?? @js($initialPackageId);

            if (resolveFromProducts) {
                const votes = {};

                Object.entries(amounts).forEach(([productId, amount]) => {
                    const qty = parseInt(amount || 0, 10);

                    if (! Number.isFinite(qty) || qty <= 0) {
                        return;
                    }

                    const packageId = productPackageIds[productId] ?? productPackageIds[String(productId)];

                    if (! packageId) {
                        return;
                    }

                    votes[packageId] = (votes[packageId] || 0) + qty;
                });

                let topId = null;
                let topQty = -1;

                Object.entries(votes).forEach(([packageId, qty]) => {
                    if (qty > topQty) {
                        topQty = qty;
                        topId = packageId;
                    }
                });

                if (topId !== null) {
                    id = topId;
                }
            }

            return this.packageProfiles[id] ?? this.packageProfiles[String(id)] ?? null;
        },
        readManualOverride() {
            const raw = $wire.get('data.pallet_count') ?? $wire.data?.pallet_count ?? null;
            const override = parseInt(raw || 0, 10);

            return Number.isFinite(override) && override > 0 ? override : null;
        },
        clearManualOverride() {
            $wire.set('data.pallet_count', null);
            this.isManualPalette = false;
        },
        resolveItemsOnPalette(selected) {
            // Prefer Shipping “Items on euroaluse” when set (>1), else package profile.
            const fromShipping = parseInt(this.itemsOnEuroaluse || 0, 10);
            if (Number.isFinite(fromShipping) && fromShipping > 1) {
                return fromShipping;
            }

            const fromPackage = parseInt(selected?.items_on_palette || 0, 10);

            return Math.max(1, Number.isFinite(fromPackage) && fromPackage > 0 ? fromPackage : 1);
        },
        recalculate() {
            // Drop manual override and recompute from rolls ÷ euroaluse / items on palette.
            this.clearManualOverride();
            this.amountsFingerprint = '';
            this.update({ skipAmountReset: true });
        },
        buildOverloadWarning(rolls, pallets) {
            if (rolls <= 0 || pallets <= 0) {
                return '';
            }

            const recommended = Math.max(1, Math.ceil(rolls / this.maxRollsPerPallet));
            if (pallets >= recommended) {
                return '';
            }

            const full = Math.floor(rolls / this.maxRollsPerPallet);
            const remainder = rolls % this.maxRollsPerPallet;

            if (remainder === 0) {
                return rolls + ' rolls on ' + pallets + ' pallet(s) exceeds max ' + this.maxRollsPerPallet + '/pallet. Needs ' + recommended + ' pallets.';
            }

            return rolls + ' rolls on ' + pallets + ' pallet(s) exceeds max ' + this.maxRollsPerPallet + '/pallet. Needs ' + recommended + ' pallets (' + full + ' full + starting ' + this.ordinal(recommended) + ').';
        },
        confirmManualPalette(nextValue) {
            const next = parseInt(nextValue, 10);
            if (! Number.isFinite(next) || next < 1) {
                return false;
            }

            if (next === this.autoPaletteCount) {
                // Same as auto — treat as clearing the override.
                this.clearManualOverride();
                this.update({ skipAmountReset: true });

                return true;
            }

            const msg = [
                'Set pallet count manually to ' + next + '?',
                '',
                'Auto calculation is ' + this.autoPaletteCount + ' pallet(s) for ' + this.packageCount + ' roll(s).',
                'If you change product quantities later, this manual value will reset and must be set again.',
            ].join('\n');

            if (! window.confirm(msg)) {
                return false;
            }

            $wire.set('data.pallet_count', next);
            this.isManualPalette = true;
            this.update({ skipAmountReset: true });

            return true;
        },
        onPaletteInput(event) {
            const raw = String(event.target.value ?? '').trim();
            this.draftPalette = raw;

            if (raw === '') {
                // Empty = back to auto
                if (this.isManualPalette && window.confirm('Clear manual pallet override and use auto (' + this.autoPaletteCount + ')?')) {
                    this.clearManualOverride();
                    this.update({ skipAmountReset: true });
                } else {
                    this.draftPalette = String(this.paletteCount || '');
                    event.target.value = this.draftPalette;
                }

                return;
            }

            const next = parseInt(raw, 10);
            if (! Number.isFinite(next) || next < 1) {
                this.draftPalette = String(this.paletteCount || '');
                event.target.value = this.draftPalette;

                return;
            }

            if (next === this.paletteCount && this.isManualPalette) {
                return;
            }

            if (! this.confirmManualPalette(next)) {
                this.draftPalette = String(this.paletteCount || '');
                event.target.value = this.draftPalette;
            }
        },
        update(options = {}) {
            const selected = this.selectedPackage();
            const amounts = this.collectAmounts();
            const fingerprint = this.amountsKey(amounts);
            const items = this.totalItems();

            // Quantities changed after a calculation → drop manual override and recalc.
            // Customers never store a pallet override; they only see the calculated count.
            if (! this.customerView && ! options.skipAmountReset && this.amountsFingerprint !== '' && fingerprint !== this.amountsFingerprint) {
                if (this.readManualOverride() !== null) {
                    this.clearManualOverride();
                }
            }
            this.amountsFingerprint = fingerprint;

            if (! selected) {
                this.packageCount = 0;
                this.paletteCount = 0;
                this.autoPaletteCount = 0;
                this.recommendedPaletteCount = 0;
                this.itemsOnPalette = 0;
                this.isManualPalette = false;
                this.overloadWarning = '';
                this.draftPalette = '';
                this.totals = {
                    totalWeight: 0,
                    plastic: 0,
                    cardboardI: 0,
                    cardboardII: 0,
                    wood: 0,
                };

                return;
            }

            const itemsOnPalette = this.resolveItemsOnPalette(selected);
            this.itemsOnPalette = itemsOnPalette;
            this.packageCount = items;
            this.autoPaletteCount = items > 0 ? Math.max(1, Math.ceil(items / itemsOnPalette)) : 0;

            const manual = this.customerView ? null : this.readManualOverride();
            this.isManualPalette = manual !== null;
            this.paletteCount = manual ?? this.autoPaletteCount;
            this.draftPalette = this.paletteCount > 0 ? String(this.paletteCount) : '';
            this.recommendedPaletteCount = items > 0 ? Math.max(1, Math.ceil(items / this.maxRollsPerPallet)) : 0;
            this.overloadWarning = this.buildOverloadWarning(this.packageCount, this.paletteCount);

            this.totals.plastic = this.packageCount * (parseFloat(selected.plastic_weight || 0) || 0);
            this.totals.cardboardI = this.packageCount * (parseFloat(selected.cardboard_i_weight || 0) || 0);
            this.totals.cardboardII = this.packageCount * (parseFloat(selected.cardboard_ii_weight || 0) || 0);
            this.totals.wood = this.paletteCount * (parseFloat(selected.palette_weight || 0) || 0);
            this.totals.totalWeight = this.packageCount * (parseFloat(selected.total_weight || 0) || 0) + this.totals.wood;
        },
    }"
    x-on:order-amounts-changed.window="update()"
    x-init="
        update();
        $wire.$watch('data.order_amounts', () => update(), { deep: true });
        $wire.$watch('data.package_id', () => update());
        $wire.$watch('data.pallet_count', () => update({ skipAmountReset: true }));
    "
    @class([
        'fi-order-package-summary',
        'max-w-xl rounded-lg border border-gray-200 bg-gray-100 px-3 py-2 dark:border-gray-700 dark:bg-gray-800' => (bool) ($customerView ?? false),
        'rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900' => ! (bool) ($customerView ?? false),
    ])
>
    @if ((bool) ($customerView ?? false))
        <div class="text-xs font-medium text-gray-500 dark:text-gray-400">Package</div>
        <dl class="mt-1.5 grid grid-cols-3 gap-x-3 gap-y-1.5 text-xs">
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Number of packages</dt>
                <dd class="font-medium text-gray-900 dark:text-white" x-text="packageCount"></dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Palletes</dt>
                <dd class="font-medium text-gray-900 dark:text-white" x-text="paletteCount"></dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Total package weight</dt>
                <dd class="font-medium text-gray-900 dark:text-white" x-text="formatKg(totals.totalWeight)"></dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Plastic</dt>
                <dd class="font-medium text-gray-900 dark:text-white" x-text="formatKg(totals.plastic)"></dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Cardboard I</dt>
                <dd class="font-medium text-gray-900 dark:text-white" x-text="formatKg(totals.cardboardI)"></dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Cardboard II</dt>
                <dd class="font-medium text-gray-900 dark:text-white" x-text="formatKg(totals.cardboardII)"></dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Wood (palletes)</dt>
                <dd class="font-medium text-gray-900 dark:text-white" x-text="formatKg(totals.wood)"></dd>
            </div>
        </dl>
    @else
    <div class="mb-3 flex items-center justify-between gap-3">
        <div class="text-sm font-semibold text-gray-900 dark:text-white">Package</div>
        <button
            type="button"
            class="rounded border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:border-gray-900 hover:text-gray-900 dark:border-gray-600 dark:bg-gray-950 dark:text-gray-200 dark:hover:border-gray-400 dark:hover:text-white"
            x-on:click="recalculate()"
            title="Clear manual pallet override and recalculate from rolls ÷ items on palette"
        >Recalculate</button>
    </div>

    <div
        class="mb-3 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
        x-show="overloadWarning"
        x-cloak
        x-text="overloadWarning"
        role="alert"
    ></div>

    <div
        class="mb-3 rounded-lg border border-sky-300 bg-sky-50 px-3 py-2 text-sm text-sky-950 dark:border-sky-700 dark:bg-sky-950/40 dark:text-sky-100"
        x-show="isManualPalette && !overloadWarning"
        x-cloak
        role="status"
    >
        Manual pallet override is active. Changing roll quantities will reset it to auto.
    </div>

    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs text-gray-500 dark:text-gray-400">Number of packages</div>
            <div class="mt-1 text-lg font-semibold text-gray-900 dark:text-white" x-text="packageCount"></div>
        </div>

        <div
            class="rounded-lg border p-3 dark:border-gray-700"
            :class="isManualPalette || overloadWarning
                ? (overloadWarning
                    ? 'border-amber-400 bg-amber-50/60 dark:border-amber-600 dark:bg-amber-950/30'
                    : 'border-sky-400 bg-sky-50/60 dark:border-sky-600 dark:bg-sky-950/30')
                : 'border-gray-200'"
        >
            <div class="flex items-center justify-between gap-2">
                <div class="text-xs text-gray-500 dark:text-gray-400">Palletes</div>
                <span
                    class="rounded px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wider"
                    x-show="isManualPalette"
                    x-cloak
                    :class="overloadWarning
                        ? 'bg-amber-200 text-amber-950 dark:bg-amber-800 dark:text-amber-50'
                        : 'bg-sky-200 text-sky-950 dark:bg-sky-800 dark:text-sky-50'"
                >Manual</span>
            </div>
            <div class="mt-1 flex items-center gap-2">
                <input
                    type="number"
                    min="1"
                    step="1"
                    inputmode="numeric"
                    class="w-20 rounded border border-gray-300 bg-white px-2 py-1 text-lg font-semibold text-gray-900 outline-none focus:border-gray-900 dark:border-gray-600 dark:bg-gray-950 dark:text-white"
                    :class="isManualPalette ? (overloadWarning ? 'border-amber-500' : 'border-sky-500') : ''"
                    x-model="draftPalette"
                    x-on:change="onPaletteInput($event)"
                    x-on:keydown.enter.prevent="$event.target.blur()"
                    :aria-label="'Pallet count'"
                />
                <button
                    type="button"
                    class="text-[10px] uppercase tracking-wider text-gray-500 underline-offset-2 hover:text-gray-900 hover:underline dark:hover:text-white"
                    x-show="isManualPalette"
                    x-cloak
                    x-on:click="
                        if (window.confirm('Clear manual override and use auto (' + autoPaletteCount + ')?')) {
                            clearManualOverride();
                            update({ skipAmountReset: true });
                        }
                    "
                >Use auto</button>
            </div>
            <div
                class="mt-1 text-xs text-gray-500 dark:text-gray-400"
                x-show="itemsOnPalette > 0 && !isManualPalette"
                x-text="'Auto: ÷ ' + itemsOnPalette + ' / palette'"
            ></div>
            <div
                class="mt-1 text-xs text-gray-500 dark:text-gray-400"
                x-show="autoPaletteCount > 0 && isManualPalette"
                x-text="'Auto would be ' + autoPaletteCount + ' (÷ ' + itemsOnPalette + ')'"
            ></div>
            <div
                class="mt-1 text-xs font-medium text-amber-800 dark:text-amber-200"
                x-show="recommendedPaletteCount > paletteCount"
                x-text="'Safe max {{ (int) $maxRollsPerPallet }}/pallet → ' + recommendedPaletteCount + ' pallet(s)'"
            ></div>
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs text-gray-500 dark:text-gray-400">Total package weight</div>
            <div class="mt-1 text-lg font-semibold text-gray-900 dark:text-white" x-text="formatKg(totals.totalWeight)"></div>
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs text-gray-500 dark:text-gray-400">Plastic</div>
            <div class="mt-1 font-semibold text-gray-900 dark:text-white" x-text="formatKg(totals.plastic)"></div>
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs text-gray-500 dark:text-gray-400">Cardboard I</div>
            <div class="mt-1 font-semibold text-gray-900 dark:text-white" x-text="formatKg(totals.cardboardI)"></div>
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs text-gray-500 dark:text-gray-400">Cardboard II</div>
            <div class="mt-1 font-semibold text-gray-900 dark:text-white" x-text="formatKg(totals.cardboardII)"></div>
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700 md:col-span-2 xl:col-span-3">
            <div class="text-xs text-gray-500 dark:text-gray-400">Wood (palletes)</div>
            <div class="mt-1 font-semibold text-gray-900 dark:text-white" x-text="formatKg(totals.wood)"></div>
        </div>
    </div>
    @endif
</div>
