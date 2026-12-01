(() => {
    if (window.__ssDoubleClickCellEditBound) {
        return;
    }

    window.__ssDoubleClickCellEditBound = true;

    const EDITABLE_CELL = '[data-ss-cell-edit="1"]';
    const INTERACTIVE = 'input, textarea, select, button, [contenteditable="true"]';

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
        const target = event.target;
        if (! target?.closest) {
            return null;
        }

        if (target.closest(INTERACTIVE)) {
            return null;
        }

        return target.closest(EDITABLE_CELL);
    };

    // Filament wraps clickable-record cells in <a class="fi-ta-col">. Block that
    // navigation on double-click-editable fields so the first click of a dblclick
    // (and ordinary single clicks) do not open the record.
    document.addEventListener('click', (event) => {
        const cell = editableCellFromEvent(event);
        if (! cell) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
    }, true);

    document.addEventListener('auxclick', (event) => {
        const cell = editableCellFromEvent(event);
        if (! cell) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
    }, true);

    document.addEventListener('dblclick', (event) => {
        const cell = editableCellFromEvent(event);
        if (! cell) {
            return;
        }

        const recordKey = cell.getAttribute('data-ss-record-key') || '';
        const field = cell.getAttribute('data-ss-cell-field') || '';
        if (! recordKey || ! field) {
            return;
        }

        const wire = findLivewire(cell);
        if (! wire || typeof wire.openDoubleClickCellEdit !== 'function') {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        wire.openDoubleClickCellEdit(recordKey, field);
    }, true);
})();
