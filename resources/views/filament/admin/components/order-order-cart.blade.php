@php
    $customerCart = \App\Support\CustomerVisibleStock::isCustomerViewer();
    $customerCounts = $customerCart ? $this->customerOrderPackageCounts() : null;
    $cartItems = $customerCart
        ? ((int) ($customerCounts['packages'] ?? 0) + (int) ($customerCounts['reserve'] ?? 0))
        : $this->orderCartCount();
    $cartPallets = $customerCart ? (int) ($customerCounts['palletes'] ?? 0) : 0;
    $cartBadge = $customerCart ? $cartItems.' ('.$cartPallets.')' : (string) $cartItems;
    $cartBadgeTitle = $customerCart
        ? $cartItems.' item(s) · '.$cartPallets.' pallet(s)'
        : 'Order cart';
    $cartEmptyHint = $customerCart
        ? 'Cart is empty. Set quantities in the product list.'
        : 'Cart is empty. Use Quick order or set quantities in the product list.';
@endphp
<div
    class="fi-cargo-order-cart"
    wire:key="order-order-cart"
    x-data="{ open: @entangle('orderCartOpen') }"
    x-cloak
    data-order-cart-empty-hint="{{ $cartEmptyHint }}"
>
    <button
        type="button"
        class="fi-cargo-order-cart__fab"
        wire:click="toggleOrderCart"
        title="{{ $cartBadgeTitle }}"
        data-order-cart-fab
    >
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" class="fi-cargo-order-cart__fab-icon" aria-hidden="true">
            <path d="M2.25 2.25a.75.75 0 0 0 0 1.5h1.386c.17 0 .318.114.362.278l2.558 9.592a2.25 2.25 0 0 0 2.183 1.68h7.962a.75.75 0 0 0 0-1.5H8.739a.75.75 0 0 1-.728-.56l-.272-1.02h9.011a2.25 2.25 0 0 0 2.183-1.68l1.348-5.056A.75.75 0 0 0 19.81 5.25H6.197l-.5-1.876A2.25 2.25 0 0 0 3.636 1.5H2.25Z" />
            <path d="M8.25 19.5a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0ZM18.75 19.5a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Z" />
        </svg>
        @if ($cartItems > 0)
            <span class="fi-cargo-order-cart__badge" data-order-cart-badge>{{ $cartBadge }}</span>
        @else
            <span class="fi-cargo-order-cart__badge" data-order-cart-badge hidden>0</span>
        @endif
    </button>

    <div
        class="fi-cargo-order-cart__panel"
        x-show="open"
        x-transition.origin.bottom.right
        style="display: none;"
    >
        <div class="fi-cargo-order-cart__header">
            <div>
                <div class="fi-cargo-order-cart__title">Order cart</div>
                <div class="fi-cargo-order-cart__subtitle">
                    <span data-order-cart-count>{{ $this->orderCartCount() }}</span> item(s) on this order
                </div>
                @if (\App\Support\CustomerVisibleStock::isCustomerViewer())
                    @php($customerCounts = $this->customerOrderPackageCounts())
                    <div
                        class="fi-cargo-order-cart__package-counts"
                        data-customer-items-on-palette="{{ $this->customerOrderItemsOnPalette() }}"
                    >
                        <span>Packages: <strong data-customer-package-count>{{ $customerCounts['packages'] }}</strong></span>
                        <span>Pallets: <strong data-customer-pallet-count>{{ $customerCounts['palletes'] }}</strong></span>
                        <span>Reserve: <strong data-customer-reserve-count>{{ (int) ($customerCounts['packages'] ?? 0) + (int) ($customerCounts['reserve'] ?? 0) }}</strong></span>
                    </div>
                @endif
            </div>
            <button type="button" class="fi-cargo-order-cart__close" wire:click="toggleOrderCart" title="Close">×</button>
        </div>

        <div class="fi-cargo-order-cart__body" data-order-cart-body>
            @forelse ($this->orderCartItems as $item)
                <div class="fi-cargo-order-cart__row" data-order-cart-product="{{ $item['product_id'] }}" wire:key="order-cart-item-{{ $item['product_id'] }}-{{ $item['amount'] }}">
                    <div class="fi-cargo-order-cart__meta">
                        <div class="fi-cargo-order-cart__label">{{ $item['label'] }}</div>
                        <div class="fi-cargo-order-cart__code">{{ $item['code'] }}</div>
                    </div>
                    <div class="fi-cargo-order-cart__controls">
                        <div class="fi-cargo-order-amount-stepper">
                            <button
                                type="button"
                                class="fi-cargo-order-amount-step"
                                data-order-cart-step="-1"
                                aria-label="Decrease amount"
                                @disabled(((int) ($item['amount'] ?? 0)) <= 0)
                            >−</button>
                            <input
                                type="number"
                                min="0"
                                step="1"
                                max="{{ (int) ($item['max'] ?? 0) }}"
                                class="fi-cargo-order-amount-input fi-cargo-order-cart__qty"
                                data-order-cart-qty
                                value="{{ $item['amount'] }}"
                                aria-label="Amount"
                            >
                            <button
                                type="button"
                                class="fi-cargo-order-amount-step"
                                data-order-cart-step="1"
                                aria-label="Increase amount"
                                @disabled(((int) ($item['amount'] ?? 0)) >= (int) ($item['max'] ?? 0))
                            >+</button>
                        </div>
                        <button
                            type="button"
                            class="fi-cargo-order-cart__remove"
                            data-order-cart-remove
                            title="Remove"
                        >×</button>
                    </div>
                </div>
            @empty
                <div class="fi-cargo-order-cart__empty" data-order-cart-empty>
                    {{ $cartEmptyHint }}
                </div>
            @endforelse
        </div>

        <div class="fi-cargo-order-cart__footer">
            <button
                type="button"
                class="fi-btn fi-size-sm fi-btn-color-gray fi-cargo-order-cart__expand"
                data-order-cart-expand
                wire:click="mountAction('expandOrderCart')"
                @if ($this->orderCartCount() === 0) disabled @endif
            >
                review
            </button>
            @if ($this->customerCanSubmitFromCart())
                <x-filament::button
                    size="sm"
                    wire:click="mountAction('confirmOrderFromCart')"
                    wire:target="mountAction('confirmOrderFromCart')"
                    data-order-cart-submit
                    :disabled="$this->orderCartCount() === 0"
                >
                    order
                </x-filament::button>
                <x-filament::button
                    color="gray"
                    size="sm"
                    wire:click="mountAction('reserveFromCart')"
                    wire:target="mountAction('reserveFromCart')"
                    data-order-cart-reserve
                    :disabled="! $this->cartHasReservableItems()"
                >
                    reserve
                </x-filament::button>
            @elseif ($this->staffCanReserveFromCart())
                <x-filament::button
                    color="gray"
                    size="sm"
                    wire:click="mountAction('reserveFromCart')"
                    wire:target="mountAction('reserveFromCart')"
                    data-order-cart-reserve
                    :disabled="! $this->cartHasReservableItems()"
                >
                    reserve
                </x-filament::button>
            @endif
            @unless ($customerCart)
            <x-filament::button
                color="gray"
                size="sm"
                wire:click="mountAction('quickOrder')"
                wire:target="mountAction('quickOrder')"
            >
                quick add
            </x-filament::button>
            @endunless
            <x-filament::button
                color="gray"
                size="sm"
                class="fi-cargo-order-cart__clear"
                data-order-cart-clear
                wire:click="clearOrderCart"
                wire:target="clearOrderCart"
                wire:confirm="Clear all quantities on this order?"
                :hidden="$this->orderCartCount() === 0"
            >
                clear
            </x-filament::button>
        </div>
    </div>

    @script
    <script>
        const syncOrderAmountInputs = (productId, amount, { silent = false } = {}) => {
            const value = String(amount ?? 0)

            document.querySelectorAll(`[data-order-amount-input="${productId}"]`).forEach((input) => {
                const row = input.closest('.fi-cargo-order-row')
                if (row) {
                    row.classList.toggle('fi-cargo-order-row--ordered', parseInt(value || '0', 10) > 0)
                }

                if (input.value === value) {
                    return
                }

                input.value = value

                if (! silent) {
                    input.dispatchEvent(new Event('input', { bubbles: true }))
                    input.dispatchEvent(new Event('change', { bubbles: true }))
                }
            })
        }

        const refreshOrderCartChrome = () => {
            let count = 0
            document.querySelectorAll('[data-order-amount-input]').forEach((input) => {
                if ((parseInt(input.value || '0', 10) || 0) > 0) {
                    count++
                }
            })

            const customerCart = document.querySelector('[data-customer-package-count]') !== null
            document.querySelectorAll('[data-order-cart-badge]').forEach((badge) => {
                badge.hidden = count <= 0
            })
            document.querySelectorAll('[data-order-cart-count]').forEach((el) => {
                el.textContent = String(count)
            })

            let packages = 0
            let reserve = 0
            document.querySelectorAll('[data-order-amount-input]').forEach((input) => {
                const amount = parseInt(input.value || '0', 10)
                if (! Number.isFinite(amount) || amount <= 0) {
                    return
                }

                const row = input.closest('.fi-cargo-order-row')
                const stock = Math.max(0, parseInt(row?.dataset.orderStock || '0', 10) || 0)
                const upcoming = Math.max(0, parseInt(row?.dataset.orderUpcoming || '0', 10) || 0)
                const orderAmount = Math.min(amount, stock)
                packages += orderAmount
                reserve += Math.min(Math.max(0, amount - orderAmount), upcoming)
            })
            document.querySelectorAll('[data-customer-package-count]').forEach((el) => {
                el.textContent = String(packages)
            })
            document.querySelectorAll('[data-customer-reserve-count]').forEach((el) => {
                el.textContent = String(packages + reserve)
            })
            const paletteHolder = document.querySelector('[data-customer-items-on-palette]')
            const itemsOnPalette = Math.max(1, parseInt(paletteHolder?.dataset.customerItemsOnPalette || '20', 10) || 20)
            const pallets = packages > 0 ? Math.max(1, Math.ceil(packages / itemsOnPalette)) : 0
            document.querySelectorAll('[data-customer-pallet-count]').forEach((el) => {
                el.textContent = String(pallets)
            })
            if (customerCart) {
                const items = packages + reserve
                document.querySelectorAll('[data-order-cart-badge]').forEach((badge) => {
                    badge.textContent = items + ' (' + pallets + ')'
                    badge.hidden = items <= 0
                })
                document.querySelectorAll('[data-order-cart-fab]').forEach((fab) => {
                    fab.title = items + ' item(s) · ' + pallets + ' pallet(s)'
                })
            } else {
                document.querySelectorAll('[data-order-cart-badge]').forEach((badge) => {
                    badge.textContent = String(count)
                })
            }
            document.querySelectorAll('[data-order-cart-clear]').forEach((el) => {
                el.hidden = count <= 0
            })
            document.querySelectorAll('[data-order-cart-expand]').forEach((el) => {
                el.disabled = count <= 0
            })
            document.querySelectorAll('[data-order-cart-submit]').forEach((el) => {
                el.disabled = count <= 0
            })
            document.querySelectorAll('[data-order-cart-reserve]').forEach((el) => {
                el.disabled = count <= 0
            })
            document.querySelectorAll('[data-order-page-reserve]').forEach((el) => {
                el.disabled = count <= 0
            })
        }

        const escapeCartText = (value) => String(value ?? '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')

        const cartMetaForProduct = (productId) => {
            const input = document.querySelector(`[data-order-amount-input="${productId}"]`)
            const row = input?.closest('.fi-cargo-order-row')

            return {
                label: row?.dataset.orderCartLabel || row?.querySelector('.fi-cargo-order-name')?.textContent?.trim() || '',
                code: row?.dataset.orderCartCode || row?.querySelector('.fi-cargo-order-code')?.textContent?.trim() || '',
                max: Math.max(0, parseInt(input?.getAttribute('max') || '0', 10) || 0),
            }
        }

        const syncCartQtyStepper = (row, amount) => {
            const qty = row.querySelector('[data-order-cart-qty]')
            const max = Math.max(0, parseInt(qty?.getAttribute('max') || row.dataset.orderCartMax || '0', 10) || 0)
            const minus = row.querySelector('[data-order-cart-step="-1"]')
            const plus = row.querySelector('[data-order-cart-step="1"]')
            if (qty) {
                qty.max = String(max)
            }
            if (minus) {
                minus.disabled = amount <= 0
            }
            if (plus) {
                plus.disabled = max <= 0 || amount >= max
            }
        }

        const applyCartAmount = (productId, amount) => {
            const max = cartMetaForProduct(productId).max
            let next = parseInt(amount || '0', 10)
            if (! Number.isFinite(next) || next < 0) {
                next = 0
            }
            if (max > 0 && next > max) {
                next = max
            }
            syncOrderAmountInputs(productId, next, { silent: true })
            refreshOrderCartChrome()
            refreshOrderCartPreview()
            $wire.updateOrderCartAmount(productId, next)
        }

        const cartRowElement = (productId, amount, label, code, max) => {
            const row = document.createElement('div')
            row.className = 'fi-cargo-order-cart__row'
            row.dataset.orderCartProduct = String(productId)
            row.dataset.orderCartMax = String(max)
            row.innerHTML = `
                <div class="fi-cargo-order-cart__meta">
                    <div class="fi-cargo-order-cart__label">${escapeCartText(label)}</div>
                    <div class="fi-cargo-order-cart__code">${escapeCartText(code)}</div>
                </div>
                <div class="fi-cargo-order-cart__controls">
                    <div class="fi-cargo-order-amount-stepper">
                        <button type="button" class="fi-cargo-order-amount-step" data-order-cart-step="-1" aria-label="Decrease amount">−</button>
                        <input type="number" min="0" step="1" max="${escapeCartText(max)}" class="fi-cargo-order-amount-input fi-cargo-order-cart__qty" data-order-cart-qty value="${escapeCartText(amount)}" aria-label="Amount">
                        <button type="button" class="fi-cargo-order-amount-step" data-order-cart-step="1" aria-label="Increase amount">+</button>
                    </div>
                    <button type="button" class="fi-cargo-order-cart__remove" data-order-cart-remove title="Remove">×</button>
                </div>
            `
            syncCartQtyStepper(row, amount)

            return row
        }

        const refreshOrderCartPreview = () => {
            const body = document.querySelector('[data-order-cart-body]')
            if (! body) {
                return
            }

            const items = []
            document.querySelectorAll('[data-order-amount-input]').forEach((input) => {
                const productId = parseInt(input.getAttribute('data-order-amount-input') || '0', 10)
                const amount = parseInt(input.value || '0', 10)
                if (! productId || ! Number.isFinite(amount) || amount <= 0) {
                    return
                }

                const meta = cartMetaForProduct(productId)
                items.push({ productId, amount, label: meta.label, code: meta.code, max: meta.max })
            })

            items.sort((left, right) => left.label.localeCompare(right.label, undefined, { sensitivity: 'base' }))

            const keep = new Set(items.map((item) => String(item.productId)))
            body.querySelectorAll('[data-order-cart-product]').forEach((row) => {
                if (! keep.has(row.dataset.orderCartProduct || '')) {
                    row.remove()
                }
            })

            items.forEach((item) => {
                let row = body.querySelector(`[data-order-cart-product="${item.productId}"]`)
                if (! row) {
                    row = cartRowElement(item.productId, item.amount, item.label, item.code, item.max)
                    body.appendChild(row)
                } else {
                    row.dataset.orderCartMax = String(item.max)
                    const qty = row.querySelector('[data-order-cart-qty]')
                    if (qty && document.activeElement !== qty) {
                        qty.value = String(item.amount)
                    }
                    syncCartQtyStepper(row, item.amount)
                }
            })

            items.forEach((item) => {
                const row = body.querySelector(`[data-order-cart-product="${item.productId}"]`)
                if (row) {
                    body.appendChild(row)
                }
            })

            const empty = body.querySelector('[data-order-cart-empty]')
            if (items.length === 0) {
                if (! empty) {
                    const placeholder = document.createElement('div')
                    placeholder.className = 'fi-cargo-order-cart__empty'
                    placeholder.dataset.orderCartEmpty = ''
                    placeholder.textContent = document.querySelector('.fi-cargo-order-cart')?.dataset.orderCartEmptyHint || 'Cart is empty. Set quantities in the product list.'
                    body.appendChild(placeholder)
                }
            } else if (empty) {
                empty.remove()
            }

            if (items.length > 0) {
                const cart = document.querySelector('.fi-cargo-order-cart')
                if (cart?._x_dataStack && window.Alpine?.$data) {
                    window.Alpine.$data(cart).open = true
                }
            }
        }

        const bindOrderCartPreview = () => {
            const body = document.querySelector('[data-order-cart-body]')
            if (! body || body.dataset.orderCartPreviewBound === '1') {
                return
            }

            body.dataset.orderCartPreviewBound = '1'
            body.addEventListener('change', (event) => {
                const input = event.target.closest('[data-order-cart-qty]')
                if (! input) {
                    return
                }

                const productId = parseInt(input.closest('[data-order-cart-product]')?.dataset.orderCartProduct || '0', 10)
                if (productId > 0) {
                    applyCartAmount(productId, input.value)
                }
            })
            body.addEventListener('click', (event) => {
                const stepBtn = event.target.closest('[data-order-cart-step]')
                if (stepBtn) {
                    if (stepBtn.disabled) {
                        return
                    }

                    const row = stepBtn.closest('[data-order-cart-product]')
                    const productId = parseInt(row?.dataset.orderCartProduct || '0', 10)
                    const qty = row?.querySelector('[data-order-cart-qty]')
                    const step = parseInt(stepBtn.getAttribute('data-order-cart-step') || '0', 10)
                    const current = parseInt(qty?.value || '0', 10) || 0
                    if (productId > 0 && step !== 0) {
                        applyCartAmount(productId, current + step)
                    }
                    return
                }

                const button = event.target.closest('[data-order-cart-remove]')
                if (! button) {
                    return
                }

                const productId = parseInt(button.closest('[data-order-cart-product]')?.dataset.orderCartProduct || '0', 10)
                if (productId > 0) {
                    syncOrderAmountInputs(productId, 0, { silent: true })
                    refreshOrderCartChrome()
                    refreshOrderCartPreview()
                    $wire.removeOrderCartItem(productId)
                }
            })
        }

        window.addEventListener('order-amounts-changed', () => {
            refreshOrderCartChrome()
            refreshOrderCartPreview()
        })
        const bindOrderCartFooterFlush = () => {
            const footer = document.querySelector('.fi-cargo-order-cart__footer')
            if (! footer || footer.dataset.orderCartFlushBound === '1') {
                return
            }

            footer.dataset.orderCartFlushBound = '1'
            footer.addEventListener('pointerdown', () => {
                void window.__cargoOrderPicker?.flushPendingOrderAmounts?.()
            })
        }

        const rebindOrderCart = () => {
            bindOrderCartPreview()
            bindOrderCartFooterFlush()
        }

        rebindOrderCart()
        refreshOrderCartChrome()
        refreshOrderCartPreview()

        const hookOrderCartMorph = () => {
            if (! window.Livewire?.hook || window.__fiOrderCartMorphHooked) {
                return
            }

            window.__fiOrderCartMorphHooked = true
            window.Livewire.hook('morph.updated', () => {
                queueMicrotask(rebindOrderCart)
            })
        }

        if (window.Livewire?.hook) {
            hookOrderCartMorph()
        } else {
            document.addEventListener('livewire:init', hookOrderCartMorph)
        }
        document.addEventListener('livewire:navigated', rebindOrderCart)

        const applyOrderAmountBatch = (items) => {
            ;(items || []).forEach((item) => {
                const productId = item.productId ?? item.product_id
                const amount = item.amount
                if (! productId) {
                    return
                }
                syncOrderAmountInputs(productId, amount, { silent: true })
            })

            refreshOrderCartChrome()
            refreshOrderCartPreview()
            window.dispatchEvent(new CustomEvent('order-amounts-changed'))
            window.__cargoOrderPicker?.applyFilters?.()
            window.__cargoOrderPicker?.syncAmountSteppers?.()
        }

        $wire.on('order-amount-synced', (payload) => {
            const detail = Array.isArray(payload) ? payload[0] : payload
            if (! detail?.productId) {
                return
            }

            syncOrderAmountInputs(detail.productId, detail.amount, { silent: true })
            refreshOrderCartChrome()
            refreshOrderCartPreview()
            window.dispatchEvent(new CustomEvent('order-amounts-changed'))
            window.__cargoOrderPicker?.applyFilters?.()
            window.__cargoOrderPicker?.syncAmountSteppers?.()
        })

        $wire.on('order-amounts-batch-synced', (payload) => {
            const detail = Array.isArray(payload) ? payload[0] : payload
            applyOrderAmountBatch(detail?.items ?? detail ?? [])
        })
    </script>
    @endscript
</div>
