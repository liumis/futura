@php
    /** @var \App\Models\BankStatementTransaction $transaction */
    /** @var array{name: ?string, iban: ?string, is_counterpart: bool} $party */
@endphp

@if ($party['is_counterpart'])
    <div
        wire:key="bs-counterpart-{{ $transaction->getKey() }}"
        class="bs-inline-edit"
        x-data="{
            editing: false,
            editingIban: false,
            saving: false,
            value: @js($transaction->counterpart_name),
            display: @js($party['name']),
            iban: @js($party['iban'] ?? $transaction->counterpart_iban),
            draft: '',
            ibanDraft: '',
            start() {
                this.draft = this.value ?? this.display ?? '';
                this.editing = true;
                this.editingIban = false;
                this.$nextTick(() => this.$refs.input?.focus());
            },
            startIban() {
                this.ibanDraft = this.iban ?? '';
                this.editingIban = true;
                this.editing = false;
                this.$nextTick(() => this.$refs.ibanInput?.focus());
            },
            cancel() {
                this.editing = false;
                this.editingIban = false;
                this.saving = false;
            },
            async save() {
                const next = (this.draft ?? '').trim();
                const current = (this.value ?? '').trim();
                if (next === current) {
                    this.editing = false;
                    return;
                }
                this.saving = true;
                try {
                    await $wire.updateCounterpart({{ $transaction->getKey() }}, next === '' ? null : next);
                    this.value = next === '' ? null : next;
                    this.display = next === '' ? null : next;
                    this.editing = false;
                } finally {
                    this.saving = false;
                }
            },
            async saveIban() {
                const next = (this.ibanDraft ?? '').replace(/\s+/g, '').toUpperCase();
                const current = (this.iban ?? '').replace(/\s+/g, '').toUpperCase();
                if (next === current) {
                    this.editingIban = false;
                    return;
                }
                this.saving = true;
                try {
                    await $wire.updateCounterpartIban({{ $transaction->getKey() }}, next === '' ? null : next);
                    this.iban = next === '' ? null : next;
                    this.editingIban = false;
                } finally {
                    this.saving = false;
                }
            }
        }"
    >
        <button
            type="button"
            x-show="! editing && ! editingIban"
            @dblclick.prevent="start()"
            class="bs-inline-edit__trigger"
            title="Double-click to edit counterpart"
        >
            <span x-show="display" x-text="display" class="bs-inline-edit__text" :title="display || ''"></span>
            <span x-show="! display" class="bs-inline-edit__placeholder">Add counterpart</span>
        </button>
        <button
            type="button"
            x-show="! editing && ! editingIban && iban"
            @dblclick.prevent="startIban()"
            class="bs-inline-edit__trigger"
            title="Double-click to edit IBAN"
        >
            <span class="bs-inline-edit__meta" x-text="iban" :title="iban || ''"></span>
        </button>
        <button
            type="button"
            x-show="! editing && ! editingIban && ! iban"
            @dblclick.prevent="startIban()"
            class="bs-inline-edit__trigger"
            title="Double-click to add IBAN"
        >
            <span class="bs-inline-edit__placeholder">Add IBAN</span>
        </button>
        <div x-show="editing" x-cloak class="bs-inline-edit__editor">
            <input
                type="text"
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
        <div x-show="editingIban" x-cloak class="bs-inline-edit__editor">
            <input
                type="text"
                x-ref="ibanInput"
                x-model="ibanDraft"
                maxlength="64"
                class="bs-inline-edit__input"
                placeholder="IBAN"
                @keydown.enter.prevent="saveIban()"
                @keydown.escape.prevent="cancel()"
            />
            <div class="bs-inline-edit__actions">
                <button type="button" class="bs-inline-edit__save" @click="saveIban()" :disabled="saving">Save</button>
                <button type="button" class="bs-inline-edit__cancel" @click="cancel()" :disabled="saving">Cancel</button>
            </div>
        </div>
    </div>
@else
    <div class="bs-party">
        @if (filled($party['name']))
            <div class="bs-inline-edit__text" title="{{ $party['name'] }}">{{ $party['name'] }}</div>
        @endif
        @if (filled($party['iban']))
            <div class="bs-inline-edit__meta" title="{{ $party['iban'] }}">{{ $party['iban'] }}</div>
        @elseif (! filled($party['name']))
            —
        @endif
    </div>
@endif
