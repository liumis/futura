@php
    $itemsOnEuroaluse = (int) (\App\Models\ShippingSetting::defaultProvider()->items_on_euroaluse ?? 0);
@endphp
<div
    wire:ignore
    class="fi-customer-order-package-counts"
    x-data="{
        packageProfiles: @js($packageProfiles ?? []),
        productPackageIds: @js($productPackageIds ?? []),
        initialPackageId: @js($initialPackageId ?? null),
        itemsOnEuroaluse: {{ max(0, $itemsOnEuroaluse) }},
        packageCount: 0,
        paletteCount: 0,
        reserveCount: 0,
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
        selectedPackage() {
            const amounts = this.collectAmounts();
            const votes = {};
            let id = this.initialPackageId;

            Object.entries(amounts).forEach(([productId, amount]) => {
                const qty = parseInt(amount || 0, 10);

                if (! Number.isFinite(qty) || qty <= 0) {
                    return;
                }

                const packageId = this.productPackageIds[productId] ?? this.productPackageIds[String(productId)];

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

            return this.packageProfiles[id] ?? this.packageProfiles[String(id)] ?? null;
        },
        resolveItemsOnPalette(selected) {
            const fromShipping = parseInt(this.itemsOnEuroaluse || 0, 10);

            if (Number.isFinite(fromShipping) && fromShipping > 1) {
                return fromShipping;
            }

            const fromPackage = parseInt(selected?.items_on_palette || 0, 10);

            return Math.max(1, Number.isFinite(fromPackage) && fromPackage > 0 ? fromPackage : 1);
        },
        splitCounts() {
            const amounts = this.collectAmounts();
            let packages = 0;
            let reserve = 0;

            Object.entries(amounts).forEach(([productId, amount]) => {
                const qty = parseInt(amount || 0, 10);

                if (! Number.isFinite(qty) || qty <= 0) {
                    return;
                }

                const input = document.querySelector('[data-order-amount-input=\'' + productId + '\']');
                const row = input ? input.closest('.fi-cargo-order-row') : null;
                const stock = Math.max(0, parseInt((row && row.dataset.orderStock) || '0', 10) || 0);
                const upcoming = Math.max(0, parseInt((row && row.dataset.orderUpcoming) || '0', 10) || 0);
                const orderAmount = Math.min(qty, stock);
                const reserveAmount = Math.min(Math.max(0, qty - orderAmount), upcoming);

                packages += orderAmount;
                reserve += reserveAmount;
            });

            return { packages, reserve };
        },
        update() {
            const counts = this.splitCounts();
            this.packageCount = counts.packages;
            this.reserveCount = counts.packages + counts.reserve;

            if (counts.packages <= 0) {
                this.paletteCount = 0;

                return;
            }

            const itemsOnPalette = this.resolveItemsOnPalette(this.selectedPackage());
            this.paletteCount = Math.max(1, Math.ceil(counts.packages / Math.max(1, itemsOnPalette)));
        },
    }"
    x-on:order-amounts-changed.window="update()"
    x-init="
        update();
        $wire.$watch('data.order_amounts', () => update(), { deep: true });
    "
>
    <dl class="fi-customer-order-package-counts__list">
        <div>
            <dt>Number of packages</dt>
            <dd x-text="packageCount">0</dd>
        </div>
        <div>
            <dt>Number of pallets</dt>
            <dd x-text="paletteCount">0</dd>
        </div>
        <div>
            <dt>Reserve</dt>
            <dd x-text="reserveCount">0</dd>
        </div>
    </dl>
</div>
