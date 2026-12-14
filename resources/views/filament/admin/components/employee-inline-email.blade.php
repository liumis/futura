@php
    /** @var \App\Models\Employee $record */
    $field = $field ?? 'email';
    $value = (string) ($record->{$field} ?? '');
@endphp
<div
    wire:key="employee-{{ $field }}-{{ $record->getKey() }}"
    class="bs-inline-edit px-3 py-2"
    x-data="{
        editing: false,
        saving: false,
        value: @js($value),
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
            if (next === (this.value ?? '').trim()) {
                this.editing = false;
                return;
            }
            this.saving = true;
            try {
                const saved = await $wire.updateEmployeeEmail({{ (int) $record->getKey() }}, @js($field), next === '' ? null : next);
                if (saved === false) {
                    return;
                }
                this.value = saved ?? '';
                this.editing = false;
            } finally {
                this.saving = false;
            }
        }
    }"
    @click.stop
>
    <div
        x-show="! editing"
        class="bs-inline-edit__trigger w-full text-left"
        title="Double-click to edit"
        @dblclick.prevent="start()"
    >
        <span x-show="value" x-text="value" class="bs-inline-edit__text"></span>
        <span x-show="! value" class="bs-inline-edit__placeholder">—</span>
    </div>
    <div x-show="editing" x-cloak class="bs-inline-edit__editor">
        <input
            type="email"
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
