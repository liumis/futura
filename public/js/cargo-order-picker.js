(() => {
    const STORAGE = {
        view: 'fi-cargo-order-view',
        collection: 'fi-cargo-order-collection',
    };

    const stateFor = (chrome) => {
        if (! chrome.__fiCargoOrderState) {
            chrome.__fiCargoOrderState = {
                filter: 'all',
                view: 'grid',
                collection: '',
                recEditor: { open: false, colorId: 0, value: 0, top: 0, left: 0 },
            };
        }

        return chrome.__fiCargoOrderState;
    };

    const wrapFor = (chrome) => chrome.closest('.fi-cargo-order-wrap') || chrome.parentElement;

    const customerPicker = (chrome) => wrapFor(chrome)?.classList.contains('fi-cargo-order-wrap--customer') === true;

    const amountValue = (input) => {
        const max = parseInt(input.getAttribute('max') || '0', 10);
        let value = parseInt(input.value || '0', 10);
        if (! Number.isFinite(value) || value < 0) {
            value = 0;
        }
        if (Number.isFinite(max) && max > 0 && value > max) {
            value = max;
        }

        return { value, max: Number.isFinite(max) ? max : 0 };
    };

    const syncAmountStepper = (input) => {
        const stepper = input.closest('.fi-cargo-order-amount-stepper');
        if (! stepper) {
            return;
        }

        const { value, max } = amountValue(input);
        const minus = stepper.querySelector('[data-order-amount-step="-1"]');
        const plus = stepper.querySelector('[data-order-amount-step="1"]');
        if (minus) {
            minus.disabled = value <= 0;
        }
        if (plus) {
            plus.disabled = max <= 0 || value >= max;
        }

        input.disabled = max <= 0;
        const row = input.closest('.fi-cargo-order-row');
        if (row) {
            row.classList.toggle('fi-cargo-order-row--unavailable', max <= 0);
            if (max <= 0) {
                const est = row.getAttribute('data-order-est') || '';
                const customer = row.closest('.fi-cargo-order-wrap--customer') !== null;
                const label = est
                    ? (customer ? `Out of stock · ${est}` : `Out of stock · Est. ${est}`)
                    : 'Out of stock';
                row.setAttribute('data-unavailable-title', label);
                row.setAttribute('aria-label', label);
            } else {
                row.removeAttribute('data-unavailable-title');
                row.removeAttribute('aria-label');
            }
        }
    };

    const syncAmountSteppers = (root) => {
        (root || document).querySelectorAll('[data-order-amount-input]').forEach((input) => {
            syncAmountStepper(input);
        });
    };

    const readStorage = (chrome) => {
        const state = stateFor(chrome);

        try {
            if (customerPicker(chrome)) {
                state.view = 'grid';
            } else {
                const view = localStorage.getItem(STORAGE.view);
                if (view === 'grid' || view === 'list') {
                    state.view = view;
                }
            }
            try {
                localStorage.removeItem('fi-cargo-order-search');
                localStorage.removeItem('fi-cargo-order-filter');
            } catch (error) {}
            state.filter = 'all';

            const collection = localStorage.getItem(STORAGE.collection);
            if (collection) {
                state.collection = collection;
            }
        } catch (error) {}
    };

    const collectionKeys = (wrap) => [...(wrap?.querySelectorAll('[data-collection-key]') || [])]
        .map((el) => el.dataset.collectionKey)
        .filter(Boolean);

    const collectionOrderedCount = (collection) => {
        let total = 0;
        collection.querySelectorAll('.fi-cargo-order-row').forEach((row) => {
            total += rowAmount(row);
        });

        return total;
    };

    const ensureSelectedCollection = (chrome) => {
        const state = stateFor(chrome);
        const wrap = wrapFor(chrome);
        const keys = collectionKeys(wrap);

        if (keys.length === 0) {
            state.collection = '';

            return;
        }

        if (! keys.includes(state.collection)) {
            state.collection = keys[0];
            persistCollection(state);
        }
    };

    const persistCollection = (state) => {
        try {
            if (state.collection) {
                localStorage.setItem(STORAGE.collection, state.collection);
            }
        } catch (error) {}
    };

    const rowAmount = (el) => {
        const input = el.querySelector('[data-cargo-product-amount], [data-order-amount-input]');

        return parseInt((input && input.value) || '0', 10) || 0;
    };

    const rowVisible = () => true;

    const orderedRowCount = (chrome) => {
        const wrap = wrapFor(chrome);
        let count = 0;
        wrap?.querySelectorAll('.fi-cargo-order-row').forEach((row) => {
            if (rowAmount(row) > 0) {
                count++;
            }
        });

        return count;
    };

    const openOrderedCart = (chrome) => {
        if (orderedRowCount(chrome) <= 0) {
            return;
        }

        const wire = findLivewireComponent(chrome);
        if (wire && typeof wire.mountAction === 'function') {
            wire.mountAction('expandOrderCart');
        }
    };

    const isLowStock = (el) => {
        if (el.closest('.fi-cargo-order-wrap--customer')) {
            return false;
        }

        const stock = parseFloat(el.dataset.stockMeters || el.getAttribute('data-stock-meters') || '0');
        const btn = el.querySelector('[data-recommended-stock]');
        const recommended = parseFloat(
            (btn && (btn.dataset.recommendedValue || btn.getAttribute('data-recommended-value')))
            || el.dataset.recommendedMeters
            || el.getAttribute('data-recommended-meters')
            || '0',
        );

        return recommended > 0 && stock < recommended;
    };

    const syncOrderedClasses = (wrap) => {
        if (! wrap) {
            return;
        }

        wrap.querySelectorAll('.fi-cargo-order-row').forEach((row) => {
            row.classList.toggle('fi-cargo-order-row--ordered', rowAmount(row) > 0);
            row.classList.toggle('fi-cargo-order-row--low-stock', isLowStock(row));
        });
    };

    const applyFilters = (chrome) => {
        const state = stateFor(chrome);
        const wrap = wrapFor(chrome);
        if (! wrap) {
            return;
        }

        wrap.querySelectorAll('.fi-cargo-order-row').forEach((row) => {
            const visible = rowVisible(state, row);
            row.classList.toggle('is-filtered-out', ! visible);
            row.classList.toggle('fi-cargo-order-row--low-stock', isLowStock(row));
            row.classList.toggle('fi-cargo-order-row--ordered', rowAmount(row) > 0);
        });

        let visibleCount = 0;

        wrap.querySelectorAll('[data-collection-key]').forEach((collection) => {
            const rows = collection.querySelectorAll('.fi-cargo-order-row');
            let anyVisible = rows.length === 0;
            rows.forEach((row) => {
                if (! row.classList.contains('is-filtered-out')) {
                    anyVisible = true;
                }
            });

            const selected = collection.dataset.collectionKey === state.collection;
            const hidden = ! selected || ! anyVisible;
            collection.classList.toggle('is-filtered-out', hidden);
            collection.classList.remove('is-collapsed');
            collection.setAttribute('data-collapsed', 'false');

            if (! hidden) {
                rows.forEach((row) => {
                    if (! row.classList.contains('is-filtered-out')) {
                        visibleCount++;
                    }
                });
            }
        });

        syncCollectionTabs(chrome);

        const empty = chrome.querySelector('[data-cargo-order-empty]');
        if (empty) {
            const hasRows = wrap.querySelector('.fi-cargo-order-row') !== null;
            empty.hidden = ! hasRows || visibleCount > 0;
        }
    };

    const applyViewClass = (chrome) => {
        const state = stateFor(chrome);
        const wrap = wrapFor(chrome);
        if (! wrap) {
            return;
        }
        wrap.classList.toggle('fi-cargo-order-wrap--grid', state.view === 'grid');

        const head = chrome.querySelector('[data-cargo-order-head]');
        if (head) {
            head.hidden = state.view !== 'list';
        }
    };

    const collectionLabel = (collection) => {
        const name = collection.querySelector('.fi-cargo-order-collection-name');

        return (name?.textContent || collection.dataset.collectionKey || '').trim();
    };

    const syncCollectionTabs = (chrome) => {
        const state = stateFor(chrome);
        const wrap = wrapFor(chrome);
        const host = chrome.querySelector('[data-cargo-order-collections]');
        if (! wrap || ! host) {
            return;
        }

        ensureSelectedCollection(chrome);

        const collections = [...wrap.querySelectorAll('[data-collection-key]')];
        const signature = collections.map((collection) => collection.dataset.collectionKey).join('|');

        if (host.dataset.collectionSignature !== signature) {
            host.dataset.collectionSignature = signature;
            host.replaceChildren();

            collections.forEach((collection) => {
                const key = collection.dataset.collectionKey;
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'fi-cargo-order-collection-tab';
                button.dataset.cargoOrderCollection = key;
                button.setAttribute('role', 'tab');

                const label = document.createElement('span');
                label.textContent = collectionLabel(collection);

                const count = document.createElement('span');
                count.className = 'fi-cargo-order-collection-tab__count';
                count.dataset.cargoOrderCollectionCount = key;

                button.append(label, count);
                host.append(button);
            });
        }

        host.querySelectorAll('[data-cargo-order-collection]').forEach((button) => {
            const key = button.dataset.cargoOrderCollection;
            const collection = wrap.querySelector(`[data-collection-key="${key}"]`);
            const ordered = collection ? collectionOrderedCount(collection) : 0;
            const count = button.querySelector('[data-cargo-order-collection-count]');

            button.classList.toggle('is-active', key === state.collection);
            button.classList.toggle('is-ordered', ordered > 0);
            button.setAttribute('aria-selected', key === state.collection ? 'true' : 'false');

            if (count) {
                count.textContent = '(' + ordered + ')';
            }
        });
    };

    const syncCollapsedClasses = (chrome) => {
        applyFilters(chrome);
    };

    const setCollection = (chrome, key) => {
        const state = stateFor(chrome);
        state.collection = key || '';
        persistCollection(state);
        applyFilters(chrome);
    };

    const syncToolbar = (chrome) => {
        const state = stateFor(chrome);

        chrome.querySelectorAll('[data-cargo-order-ordered]').forEach((btn) => {
            btn.disabled = orderedRowCount(chrome) <= 0;
        });

        chrome.querySelectorAll('[data-cargo-order-view]').forEach((btn) => {
            btn.classList.toggle('is-active', btn.dataset.cargoOrderView === state.view);
        });
    };

    const closeRecommendedEditor = (chrome) => {
        const state = stateFor(chrome);
        state.recEditor.open = false;
        const pop = chrome.querySelector('[data-cargo-order-rec-popover]');
        if (pop) {
            pop.hidden = true;
        }
    };

    const openRecommendedEditor = (chrome, colorId, event) => {
        event.preventDefault();
        event.stopPropagation();
        const btn = event.currentTarget;
        const amount = parseInt(btn?.dataset?.recommendedValue || '0', 10) || 0;
        const rect = btn.getBoundingClientRect();
        const width = 220;
        const top = rect.bottom + 8;
        const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
        const state = stateFor(chrome);

        state.recEditor = {
            open: true,
            colorId: Number(colorId) || 0,
            value: amount,
            top,
            left,
        };

        const pop = chrome.querySelector('[data-cargo-order-rec-popover]');
        const input = chrome.querySelector('[data-cargo-order-rec-input]');
        if (pop) {
            pop.hidden = false;
            pop.style.top = `${top}px`;
            pop.style.left = `${left}px`;
        }
        if (input) {
            input.value = String(amount);
            queueMicrotask(() => {
                input.focus();
                input.select();
            });
        }
    };

    const flushPendingOrderAmounts = async (chrome) => {
        const wrap = wrapFor(chrome) || document;
        const wire = findLivewireComponent(chrome);
        if (! wire || typeof wire.onOrderAmountInputUpdated !== 'function') {
            return;
        }

        const updates = [];
        wrap.querySelectorAll('[data-order-amount-input]').forEach((input) => {
            if (! input.__fiOrderAmountSyncTimer && input.__fiOrderAmountPending == null) {
                return;
            }

            clearTimeout(input.__fiOrderAmountSyncTimer);
            input.__fiOrderAmountSyncTimer = null;
            const productId = parseInt(input.getAttribute('data-order-amount-input') || '0', 10);
            const amount = input.__fiOrderAmountPending ?? (parseInt(input.value || '0', 10) || 0);
            input.__fiOrderAmountPending = null;
            if (productId > 0) {
                updates.push(wire.onOrderAmountInputUpdated(productId, amount));
            }
        });

        if (updates.length > 0) {
            await Promise.all(updates);
        }
    };

    const findLivewireComponent = (chrome) => {
        const root = chrome.closest('[wire\\:id]');
        const id = root?.getAttribute('wire:id');
        if (! id || ! window.Livewire?.find) {
            return null;
        }

        try {
            return window.Livewire.find(id);
        } catch (error) {
            return null;
        }
    };

    const saveRecommendedEditor = async (chrome) => {
        const state = stateFor(chrome);
        const input = chrome.querySelector('[data-cargo-order-rec-input]');
        const colorId = Number(state.recEditor.colorId) || 0;
        const amount = Math.max(0, parseInt(input?.value ?? state.recEditor.value, 10) || 0);
        const wrap = wrapFor(chrome) || document;
        const wire = findLivewireComponent(chrome);

        if (colorId > 0 && wire && typeof wire.updateColorRecommendedStock === 'function') {
            await wire.updateColorRecommendedStock(colorId, amount);
        }

        wrap.querySelectorAll(`[data-recommended-stock][data-color-id="${colorId}"]`).forEach((el) => {
            el.dataset.recommendedValue = String(amount);
            const label = el.querySelector('[data-rec-label]');
            if (label) {
                label.textContent = String(amount);
            }
        });

        wrap.querySelectorAll(`.fi-cargo-order-row[data-color-id="${colorId}"]`).forEach((row) => {
            row.dataset.recommendedMeters = String(amount);
        });

        applyFilters(chrome);
        closeRecommendedEditor(chrome);
    };

    const setView = (chrome, view) => {
        const state = stateFor(chrome);
        if (customerPicker(chrome)) {
            state.view = 'grid';
            syncToolbar(chrome);
            applyViewClass(chrome);
            applyFilters(chrome);

            return;
        }
        state.view = view;
        try {
            localStorage.setItem(STORAGE.view, view);
        } catch (error) {}
        syncToolbar(chrome);
        applyViewClass(chrome);
        applyFilters(chrome);
    };

    const bindChrome = (chrome) => {
        if (chrome.dataset.fiCargoOrderBound === '1') {
            readStorage(chrome);
            ensureSelectedCollection(chrome);
            syncToolbar(chrome);
            applyViewClass(chrome);
            applyFilters(chrome);
            syncOrderedClasses(wrapFor(chrome));

            return;
        }

        chrome.dataset.fiCargoOrderBound = '1';
        readStorage(chrome);
        ensureSelectedCollection(chrome);
        syncToolbar(chrome);
        applyViewClass(chrome);
        applyFilters(chrome);
        syncOrderedClasses(wrapFor(chrome));

        chrome.querySelectorAll('[data-cargo-order-ordered]').forEach((btn) => {
            btn.addEventListener('click', () => openOrderedCart(chrome));
        });

        chrome.querySelectorAll('[data-cargo-order-view]').forEach((btn) => {
            btn.addEventListener('click', () => setView(chrome, btn.dataset.cargoOrderView));
        });

        chrome.querySelector('[data-cargo-order-collections]')?.addEventListener('click', (event) => {
            const button = event.target.closest('[data-cargo-order-collection]');
            if (button?.dataset.cargoOrderCollection) {
                setCollection(chrome, button.dataset.cargoOrderCollection);
            }
        });

        chrome.querySelector('[data-cargo-order-rec-save]')?.addEventListener('click', () => {
            void saveRecommendedEditor(chrome);
        });
        chrome.querySelector('[data-cargo-order-rec-cancel]')?.addEventListener('click', () => closeRecommendedEditor(chrome));
        chrome.querySelector('[data-cargo-order-rec-input]')?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                void saveRecommendedEditor(chrome);
            }
        });

        const wrap = wrapFor(chrome);
        if (wrap && wrap.dataset.fiCargoOrderWrapBound !== '1') {
            wrap.dataset.fiCargoOrderWrapBound = '1';

            wrap.addEventListener('input', (event) => {
                if (event.target.matches('[data-order-amount-input]')) {
                    const max = parseInt(event.target.getAttribute('max') || '0', 10);
                    let v = parseInt(event.target.value || '0', 10);
                    if (! Number.isFinite(v) || v < 0) {
                        v = 0;
                    }
                    if (Number.isFinite(max) && max > 0 && v > max) {
                        v = max;
                        event.target.value = String(max);
                    }

                    const productId = parseInt(event.target.getAttribute('data-order-amount-input') || '0', 10);
                    const wire = findLivewireComponent(chrome);
                    if (productId > 0 && wire && typeof wire.onOrderAmountInputUpdated === 'function') {
                        clearTimeout(event.target.__fiOrderAmountSyncTimer);
                        event.target.__fiOrderAmountPending = v;
                        event.target.__fiOrderAmountSyncTimer = setTimeout(() => {
                            event.target.__fiOrderAmountSyncTimer = null;
                            const pending = event.target.__fiOrderAmountPending;
                            event.target.__fiOrderAmountPending = null;
                            wire.onOrderAmountInputUpdated(productId, pending);
                        }, 300);
                    }
                }

                if (event.target.matches('[data-cargo-product-amount]')) {
                    const productId = parseInt(event.target.getAttribute('data-cargo-product-amount') || '0', 10);
                    let v = parseInt(event.target.value || '0', 10);
                    if (! Number.isFinite(v) || v < 0) {
                        v = 0;
                    }
                    const wire = findLivewireComponent(chrome);
                    if (productId > 0 && wire && typeof wire.onCargoAmountInputUpdated === 'function') {
                        clearTimeout(event.target.__fiCargoAmountSyncTimer);
                        event.target.__fiCargoAmountSyncTimer = setTimeout(() => {
                            wire.onCargoAmountInputUpdated(productId, v);
                        }, 300);
                    }
                }

                if (event.target.matches('[data-cargo-product-cost]')) {
                    const productId = parseInt(event.target.getAttribute('data-cargo-product-cost') || '0', 10);
                    const wire = findLivewireComponent(chrome);
                    if (productId > 0 && wire && typeof wire.onCargoCostInputUpdated === 'function') {
                        clearTimeout(event.target.__fiCargoCostSyncTimer);
                        event.target.__fiCargoCostSyncTimer = setTimeout(() => {
                            wire.onCargoCostInputUpdated(productId, event.target.value);
                        }, 300);
                    }
                }

                if (event.target.matches('[data-cargo-product-amount], [data-order-amount-input]')) {
                    const row = event.target.closest('.fi-cargo-order-row');
                    if (row) {
                        row.classList.toggle('fi-cargo-order-row--ordered', rowAmount(row) > 0);
                    }
                    applyFilters(chrome);
                    syncToolbar(chrome);
                    if (event.target.matches('[data-order-amount-input]')) {
                        syncAmountStepper(event.target);
                        window.dispatchEvent(new CustomEvent('order-amounts-changed'));
                    }
                }
            });

            wrap.addEventListener('change', (event) => {
                if (event.target.matches('[data-cargo-product-amount]')) {
                    applyFilters(chrome);
                    syncToolbar(chrome);
                    const productId = parseInt(event.target.getAttribute('data-cargo-product-amount') || '0', 10);
                    let amount = parseInt(event.target.value || '0', 10);
                    if (! Number.isFinite(amount) || amount < 0) {
                        amount = 0;
                    }
                    clearTimeout(event.target.__fiCargoAmountSyncTimer);
                    const wire = findLivewireComponent(chrome);
                    if (productId > 0 && wire && typeof wire.onCargoAmountInputUpdated === 'function') {
                        wire.onCargoAmountInputUpdated(productId, amount);
                    }

                    return;
                }

                if (event.target.matches('[data-cargo-product-cost]')) {
                    const productId = parseInt(event.target.getAttribute('data-cargo-product-cost') || '0', 10);
                    clearTimeout(event.target.__fiCargoCostSyncTimer);
                    const wire = findLivewireComponent(chrome);
                    if (productId > 0 && wire && typeof wire.onCargoCostInputUpdated === 'function') {
                        wire.onCargoCostInputUpdated(productId, event.target.value);
                    }

                    return;
                }

                if (event.target.matches('[data-order-amount-input]')) {
                    applyFilters(chrome);
                    syncToolbar(chrome);

                    const productId = parseInt(event.target.getAttribute('data-order-amount-input') || '0', 10);
                    let amount = parseInt(event.target.value || '0', 10);
                    if (! Number.isFinite(amount) || amount < 0) {
                        amount = 0;
                    }
                    const max = parseInt(event.target.getAttribute('max') || '0', 10);
                    if (Number.isFinite(max) && max > 0 && amount > max) {
                        amount = max;
                        event.target.value = String(max);
                    }

                    clearTimeout(event.target.__fiOrderAmountSyncTimer);
                    event.target.__fiOrderAmountSyncTimer = null;
                    event.target.__fiOrderAmountPending = null;
                    const wire = findLivewireComponent(chrome);
                    if (productId > 0 && wire && typeof wire.onOrderAmountInputUpdated === 'function') {
                        wire.onOrderAmountInputUpdated(productId, amount);
                    }

                    syncAmountStepper(event.target);

                    return;
                }

                if (event.target.matches('[data-cargo-product-amount]')) {
                    applyFilters(chrome);
                    syncToolbar(chrome);
                }
            });

            wrap.addEventListener('click', (event) => {
                const stepBtn = event.target.closest('[data-order-amount-step]');
                if (stepBtn && wrap.contains(stepBtn) && ! stepBtn.disabled) {
                    event.preventDefault();
                    const input = stepBtn.closest('.fi-cargo-order-amount-stepper')?.querySelector('[data-order-amount-input]');
                    if (input) {
                        const step = parseInt(stepBtn.getAttribute('data-order-amount-step') || '0', 10);
                        const { value, max } = amountValue(input);
                        let next = value + (Number.isFinite(step) ? step : 0);
                        if (next < 0) {
                            next = 0;
                        }
                        if (max > 0 && next > max) {
                            next = max;
                        }
                        input.value = String(next);
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                    }

                    return;
                }

                const recBtn = event.target.closest('[data-recommended-stock]');
                if (recBtn && ! recBtn.classList.contains('is-disabled')) {
                    openRecommendedEditor(chrome, recBtn.dataset.colorId, {
                        preventDefault: () => event.preventDefault(),
                        stopPropagation: () => event.stopPropagation(),
                        currentTarget: recBtn,
                    });
                }
            });
        }

        window.__cargoOrderPicker = {
            openRecommendedEditor: (colorId, event) => openRecommendedEditor(chrome, colorId, event),
            closeRecommendedEditor: () => closeRecommendedEditor(chrome),
            applyFilters: () => applyFilters(chrome),
            syncAmountSteppers: () => syncAmountSteppers(wrapFor(chrome) || document),
            flushPendingOrderAmounts: () => flushPendingOrderAmounts(chrome),
        };

        syncAmountSteppers(wrapFor(chrome) || document);
        (wrapFor(chrome) || document).querySelectorAll('[data-order-amount-input]').forEach((input) => {
            const { value } = amountValue(input);
            if (input.value !== String(value)) {
                input.value = String(value);
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
        });
    };

    let unavailableTip = null;

    const unavailableTipEl = () => {
        if (unavailableTip && document.body.contains(unavailableTip)) {
            return unavailableTip;
        }

        unavailableTip = document.createElement('div');
        unavailableTip.className = 'fi-cargo-order-stock-tip';
        unavailableTip.hidden = true;
        document.body.appendChild(unavailableTip);

        return unavailableTip;
    };

    const hideUnavailableTip = () => {
        if (unavailableTip) {
            unavailableTip.hidden = true;
        }
    };

    const showUnavailableTip = (row) => {
        const label = row.getAttribute('data-unavailable-title') || '';
        if (label === '') {
            hideUnavailableTip();
            return;
        }

        const tip = unavailableTipEl();
        const rect = row.getBoundingClientRect();
        tip.textContent = label;
        tip.hidden = false;
        tip.style.left = `${Math.round(rect.left + (rect.width / 2))}px`;
        tip.style.top = `${Math.round(rect.top)}px`;
    };

    document.addEventListener('pointerover', (event) => {
        const row = event.target instanceof Element
            ? event.target.closest('.fi-cargo-order-row--unavailable')
            : null;
        if (row) {
            showUnavailableTip(row);
        }
    });

    document.addEventListener('pointerout', (event) => {
        const row = event.target instanceof Element
            ? event.target.closest('.fi-cargo-order-row--unavailable')
            : null;
        if (! row) {
            return;
        }

        const next = event.relatedTarget instanceof Element
            ? event.relatedTarget.closest('.fi-cargo-order-row--unavailable')
            : null;
        if (next !== row) {
            hideUnavailableTip();
        }
    });

    document.addEventListener('scroll', hideUnavailableTip, true);

    const alignOrderToolbarWithHeader = () => {
        const header = document.querySelector('.fi-page .fi-header');
        const actions = header?.querySelector('.fi-header-actions-ctn');
        const toolbar = document.querySelector('.fi-cargo-order-chrome .fi-cargo-order-toolbar');

        if (! header || ! actions || ! toolbar) {
            return;
        }

        toolbar.style.marginTop = '';
        toolbar.style.paddingRight = '';
        toolbar.style.top = '';
        toolbar.style.left = '';
        toolbar.style.width = '';

        const actionsBox = actions.getBoundingClientRect();
        if (actionsBox.width < 1 || actionsBox.height < 1) {
            return;
        }

        const host = header.parentElement;
        if (! host) {
            return;
        }

        const hostBox = host.getBoundingClientRect();
        const chromeBox = toolbar.parentElement?.getBoundingClientRect() ?? hostBox;
        toolbar.style.top = `${Math.round(actionsBox.top - hostBox.top)}px`;
        toolbar.style.left = `${Math.round(chromeBox.left - hostBox.left)}px`;
        toolbar.style.width = `${Math.round(chromeBox.width)}px`;
        toolbar.style.paddingRight = `${Math.ceil(actionsBox.width + 8)}px`;
        toolbar.classList.add('fi-cargo-order-toolbar--header-row');
        header.classList.add('fi-header-has-order-toolbar');
        host.classList.add('fi-page-header-main-ctn--order-toolbar');
    };

    const boot = () => {
        document.querySelectorAll('.fi-cargo-order-chrome').forEach(bindChrome);
        alignOrderToolbarWithHeader();
    };

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        document.querySelectorAll('.fi-cargo-order-chrome').forEach((chrome) => {
            if (stateFor(chrome).recEditor.open) {
                closeRecommendedEditor(chrome);
            }
        });
    });

    document.addEventListener('click', (event) => {
        document.querySelectorAll('.fi-cargo-order-chrome').forEach((chrome) => {
            const state = stateFor(chrome);
            if (! state.recEditor.open) {
                return;
            }
            const pop = chrome.querySelector('[data-cargo-order-rec-popover]');
            if (pop && ! pop.contains(event.target) && ! event.target.closest('[data-recommended-stock]')) {
                closeRecommendedEditor(chrome);
            }
        });
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    window.addEventListener('resize', alignOrderToolbarWithHeader);
    document.addEventListener('livewire:navigated', boot);
    document.addEventListener('livewire:init', () => {
        if (! window.Livewire?.hook) {
            return;
        }
        window.Livewire.hook('morph.updated', () => {
            queueMicrotask(boot);
        });
    });

    // Back-compat no-op so any leftover x-data="fiCargoOrderPickerFactory()" does not throw.
    window.fiCargoOrderPickerFactory = () => ({
        filter: 'all',
        search: '',
        bump: 0,
        view: 'grid',
        collection: '',
        recEditor: { open: false, colorId: 0, value: 0, top: 0, left: 0 },
        init() {},
        setFilter() {},
        setView() {},
        setCollection() {},
        closeRecommendedEditor() {},
        saveRecommendedEditor() {},
        applyFilters() {},
        applyViewClass() {},
        syncCollapsedClasses() {},
        openRecommendedEditor() {},
    });
})();
