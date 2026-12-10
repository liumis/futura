(() => {
    if (window.__ssDoubleClickCellEditBound) {
        return;
    }

    window.__ssDoubleClickCellEditBound = true;

    const EDITABLE_CELL = '[data-ss-cell-edit="1"]';
    // Ignore real form controls; record-link <a> is blocked via CSS + preventDefault.
    const INTERACTIVE = 'input, textarea, select, button, [contenteditable="true"]';
    // Generous window: Mac trackpads / Windows “double-click speed” / slow clicks.
    const DOUBLE_MS = 800;
    const MOVE_PX = 28;
    const OPEN_DEDUP_MS = 900;

    /** @type {{ key: string, time: number, x: number, y: number, cell: Element } | null} */
    let lastPointer = null;
    let openedAt = 0;
    /** @type {Element | null} */
    let armedCell = null;
    /** @type {ReturnType<typeof setTimeout> | null} */
    let armTimer = null;

    const eventElement = (event) => {
        let target = event.target;

        // Safari / macOS often targets a Text node on the 2nd click of a word-select dblclick.
        if (target && target.nodeType === Node.TEXT_NODE) {
            target = target.parentElement;
        }

        return target?.closest ? target : null;
    };

    const findLivewire = (el) => {
        const root = el.closest('[wire\\:id]');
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

    const editableCellFromEvent = (event) => {
        const target = eventElement(event);
        if (! target) {
            return null;
        }

        if (target.closest(INTERACTIVE)) {
            return null;
        }

        return target.closest(EDITABLE_CELL);
    };

    const cellKey = (cell) => {
        const recordKey = cell.getAttribute('data-ss-record-key') || '';
        const field = cell.getAttribute('data-ss-cell-field') || '';

        return recordKey && field ? `${recordKey}::${field}` : '';
    };

    const clearSelection = () => {
        try {
            const selection = window.getSelection?.();
            if (selection?.removeAllRanges) {
                selection.removeAllRanges();
            }
        } catch (error) {
            // ignore
        }
    };

    const clearArmed = () => {
        if (armTimer !== null) {
            clearTimeout(armTimer);
            armTimer = null;
        }

        if (armedCell) {
            armedCell.classList.remove('ss-cell-edit--armed');
            armedCell = null;
        }
    };

    const setArmed = (cell) => {
        if (armedCell && armedCell !== cell) {
            armedCell.classList.remove('ss-cell-edit--armed');
        }

        if (armTimer !== null) {
            clearTimeout(armTimer);
        }

        armedCell = cell;
        cell.classList.add('ss-cell-edit--armed');
        armTimer = setTimeout(() => {
            if (armedCell === cell) {
                clearArmed();
            }
            if (lastPointer?.cell === cell) {
                lastPointer = null;
            }
        }, DOUBLE_MS + 50);
    };

    const callOpenEdit = (wire, recordKey, field) => {
        if (! wire) {
            return false;
        }

        try {
            if (typeof wire.call === 'function') {
                wire.call('openDoubleClickCellEdit', recordKey, field);

                return true;
            }
        } catch (error) {
            // fall through
        }

        try {
            if (typeof wire.openDoubleClickCellEdit === 'function') {
                wire.openDoubleClickCellEdit(recordKey, field);

                return true;
            }
        } catch (error) {
            // fall through
        }

        try {
            if (typeof wire.$call === 'function') {
                wire.$call('openDoubleClickCellEdit', recordKey, field);

                return true;
            }
        } catch (error) {
            // fall through
        }

        return false;
    };

    const openEdit = (cell) => {
        const recordKey = cell.getAttribute('data-ss-record-key') || '';
        const field = cell.getAttribute('data-ss-cell-field') || '';
        if (! recordKey || ! field) {
            return;
        }

        // Dedup synthetic + native dblclick + pointerup paths.
        if ((Date.now() - openedAt) < OPEN_DEDUP_MS) {
            return;
        }

        const wire = findLivewire(cell);
        if (! callOpenEdit(wire, recordKey, field)) {
            return;
        }

        openedAt = Date.now();
        lastPointer = null;
        clearArmed();
        clearSelection();
    };

    const blockNavigation = (event) => {
        event.preventDefault();
        event.stopPropagation();
        if (typeof event.stopImmediatePropagation === 'function') {
            event.stopImmediatePropagation();
        }
    };

    const isPrimaryPointer = (event) => {
        if (typeof event.button === 'number' && event.button !== 0) {
            return false;
        }

        // Ignore multi-touch / pen eraser noise.
        if (typeof event.isPrimary === 'boolean' && ! event.isPrimary) {
            return false;
        }

        return true;
    };

    const registerDouble = (event, cell) => {
        const key = cellKey(cell);
        if (! key) {
            lastPointer = null;
            clearArmed();

            return false;
        }

        const now = Date.now();
        const x = event.clientX ?? 0;
        const y = event.clientY ?? 0;

        if (
            lastPointer
            && lastPointer.key === key
            && (now - lastPointer.time) <= DOUBLE_MS
            && Math.abs(x - lastPointer.x) <= MOVE_PX
            && Math.abs(y - lastPointer.y) <= MOVE_PX
        ) {
            lastPointer = null;
            openEdit(cell);

            return true;
        }

        lastPointer = { key, time: now, x, y, cell };
        setArmed(cell);

        return false;
    };

    // pointerdown fires earliest (before click / text-select / link navigation).
    document.addEventListener('pointerdown', (event) => {
        if (! isPrimaryPointer(event)) {
            return;
        }

        const cell = editableCellFromEvent(event);
        if (! cell) {
            lastPointer = null;
            clearArmed();

            return;
        }

        blockNavigation(event);
        registerDouble(event, cell);
    }, true);

    // Block Filament record-url navigation; detection already ran on pointerdown.
    // Do not registerDouble here — the same tap would count as a second click.
    document.addEventListener('click', (event) => {
        if (! isPrimaryPointer(event)) {
            return;
        }

        const cell = editableCellFromEvent(event);
        if (! cell) {
            return;
        }

        blockNavigation(event);
    }, true);

    // Environments without reliable pointer events (some remote desktops / old browsers).
    document.addEventListener('mousedown', (event) => {
        if (window.PointerEvent) {
            return;
        }

        if (! isPrimaryPointer(event)) {
            return;
        }

        const cell = editableCellFromEvent(event);
        if (! cell) {
            lastPointer = null;
            clearArmed();

            return;
        }

        blockNavigation(event);
        registerDouble(event, cell);
    }, true);

    document.addEventListener('auxclick', (event) => {
        const cell = editableCellFromEvent(event);
        if (! cell) {
            return;
        }

        blockNavigation(event);
    }, true);

    // Native dblclick backup (OS timing outside our window).
    document.addEventListener('dblclick', (event) => {
        const cell = editableCellFromEvent(event);
        if (! cell) {
            return;
        }

        blockNavigation(event);
        lastPointer = null;
        openEdit(cell);
    }, true);

    // Clear armed state when Livewire remorphs the table away.
    document.addEventListener('livewire:navigated', () => {
        lastPointer = null;
        clearArmed();
    });
})();
