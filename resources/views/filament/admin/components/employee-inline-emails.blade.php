@php
    /** @var \App\Models\Employee $record */
    $personal = (string) ($record->email ?? '');
    $company = (string) ($record->company_email ?? '');
@endphp
<div
    wire:key="employee-emails-{{ $record->getKey() }}"
    class="ss-employee-emails"
    @click.stop
>
    @foreach ([
        ['field' => 'email', 'label' => 'Personal', 'value' => $personal],
        ['field' => 'company_email', 'label' => 'Company', 'value' => $company],
    ] as $row)
        <div
            wire:key="employee-{{ $row['field'] }}-{{ $record->getKey() }}"
            class="bs-inline-edit ss-employee-emails__row"
            x-data="{
                editing: false,
                saving: false,
                value: @js($row['value']),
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
                        const saved = await $wire.updateEmployeeEmail({{ (int) $record->getKey() }}, @js($row['field']), next === '' ? null : next);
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
        >
            <div
                x-show="! editing"
                class="bs-inline-edit__trigger w-full text-left"
                title="Double-click to edit {{ strtolower($row['label']) }} email"
                @dblclick.prevent="start()"
            >
                <span class="ss-employee-emails__label">{{ $row['label'] }}</span>
                <span x-show="value" x-text="value" class="bs-inline-edit__text"></span>
                <span x-show="! value" class="bs-inline-edit__placeholder">—</span>
            </div>
            <div x-show="editing" x-cloak class="bs-inline-edit__editor">
                <div class="ss-employee-emails__label">{{ $row['label'] }}</div>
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
    @endforeach
</div>
