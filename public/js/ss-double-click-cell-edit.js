(() => {
    if (window.__ssDoubleClickCellEditBound) {
        return;
    }

    window.__ssDoubleClickCellEditBound = true;

    const EDITABLE_CELL = '[data-ss-cell-edit="1"]';
    // Ignore real form controls; Filament record-link <a.fi-ta-col> stays clickable for our detector.
    const INTERACTIVE = 'input, textarea, select, button, [contenteditable="true"]';
    // Mac trackpads / System Settings “double-click speed” need a generous window.
    const DOUBLE_MS = 550;
    const MOVE_PX = 12;

    /** @type {{ key: string, time: number, x: number, y: number } | null} */
    let lastClick = null;
    let openedAt = 0;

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

    const openEdit = (cell) => {
        const recordKey = cell.getAttribute('data-ss-record-key') || '';
        const field = cell.getAttribute('data-ss-cell-field') || '';
        if (! recordKey || ! field) {
            return;
        }

        const wire = findLivewire(cell);
        if (! wire || typeof wire.openDoubleClickCellEdit !== 'function') {
            return;
        }

        openedAt = Date.now();
        clearSelection();
        wire.openDoubleClickCellEdit(recordKey, field);
    };

    const blockRecordNavigation = (event) => {
        event.preventDefault();
        event.stopPropagation();
    };

    // Synthetic double-click: native dblclick is unreliable on Safari/macOS when the
    // first click preventDefault/stopPropagation (needed to block Filament record links).
    document.addEventListener('click', (event) => {
        // Only primary button / trackpad tap.
        if (typeof event.button === 'number' && event.button !== 0) {
            return;
        }

        const cell = editableCellFromEvent(event);
        if (! cell) {
            lastClick = null;

            return;
        }

        blockRecordNavigation(event);

        const key = cellKey(cell);
        if (! key) {
            lastClick = null;

            return;
        }

        const now = Date.now();
        const x = event.clientX ?? 0;
        const y = event.clientY ?? 0;

        if (
            lastClick
            && lastClick.key === key
            && (now - lastClick.time) <= DOUBLE_MS
            && Math.abs(x - lastClick.x) <= MOVE_PX
            && Math.abs(y - lastClick.y) <= MOVE_PX
        ) {
            lastClick = null;
            openEdit(cell);

            return;
        }

        lastClick = { key, time: now, x, y };
    }, true);

    document.addEventListener('auxclick', (event) => {
        const cell = editableCellFromEvent(event);
        if (! cell) {
            return;
        }

        blockRecordNavigation(event);
    }, true);

    // Native dblclick backup (helps when OS timing differs from our window).
    document.addEventListener('dblclick', (event) => {
        const cell = editableCellFromEvent(event);
        if (! cell) {
            return;
        }

        blockRecordNavigation(event);

        // Synthetic 2nd-click already opened — avoid mounting the action twice.
        if ((Date.now() - openedAt) < 600) {
            return;
        }

        lastClick = null;
        openEdit(cell);
    }, true);
})();
