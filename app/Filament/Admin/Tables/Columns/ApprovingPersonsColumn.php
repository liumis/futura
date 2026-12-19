<?php

namespace App\Filament\Admin\Tables\Columns;

use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Document;
use App\Models\User;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Concerns\CanBeValidated;
use Filament\Tables\Columns\Concerns\CanUpdateState;
use Filament\Tables\Columns\Contracts\Editable;
use Filament\Tables\Table;
use Illuminate\Support\Js;

class ApprovingPersonsColumn extends Column implements Editable, HasEmbeddedView
{
    use CanBeValidated;
    use CanUpdateState;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disabledClick();
    }

    public function toEmbeddedHtml(): string
    {
        $record = $this->getRecord();
        $state = $this->getState();
        $selected = is_array($state) ? array_values(array_map('intval', $state)) : [];
        $options = DocumentResource::approvingPersonOptions();

        if ($record instanceof Document) {
            foreach ($record->resolvedApprovingPersonIds() as $id) {
                if (! array_key_exists($id, $options)) {
                    $user = User::query()->find($id);
                    if ($user instanceof User) {
                        $options[$id] = $user->displayName();
                    }
                }
            }
        }

        $optionList = [];
        foreach ($options as $id => $label) {
            $optionList[] = [
                'id' => (int) $id,
                'name' => (string) $label,
            ];
        }

        $isDisabled = $this->isDisabled();
        $name = $this->getName();
        $recordKey = $this->getRecordKey();

        $component = '{
            open: false,
            search: \'\',
            isLoading: false,
            isDisabled: '.Js::from($isDisabled).',
            name: '.Js::from($name).',
            recordKey: '.Js::from($recordKey).',
            selected: '.Js::from($selected).',
            options: '.Js::from($optionList).',
            label() {
                const names = this.options
                    .filter((option) => this.selected.includes(option.id))
                    .map((option) => option.name);
                return names.length ? names.join(\', \') : \'—\';
            },
            filtered() {
                const term = this.search.trim().toLowerCase();
                if (term === \'\') {
                    return this.options;
                }
                return this.options.filter((option) => option.name.toLowerCase().includes(term));
            },
            toggle() {
                if (this.isDisabled) {
                    return;
                }
                this.open = ! this.open;
                if (this.open) {
                    this.search = \'\';
                }
            },
            close() {
                this.open = false;
            },
            async toggleUser(id) {
                if (this.isDisabled || this.isLoading) {
                    return;
                }
                if (this.selected.includes(id)) {
                    this.selected = this.selected.filter((value) => value !== id);
                } else {
                    this.selected = [...this.selected, id];
                }
                this.isLoading = true;
                try {
                    const response = await this.$wire.updateTableColumnState(this.name, this.recordKey, this.selected);
                    if (Array.isArray(response)) {
                        this.selected = response.map((value) => Number(value));
                    }
                } finally {
                    this.isLoading = false;
                }
            },
        }';

        $attributes = $this->getExtraAttributeBag()
            ->class(['fi-ta-approving-persons'])
            ->merge([
                'wire:ignore.self' => true,
                'x-data' => $component,
            ], escape: false);

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <button
                type="button"
                class="fi-ta-approving-persons-button"
                x-on:click.prevent.stop="toggle()"
                x-bind:disabled="isDisabled || isLoading"
                wire:loading.attr="disabled"
                wire:target="<?= e(implode(',', Table::LOADING_TARGETS)) ?>"
            >
                <span x-text="label()"></span>
            </button>

            <div
                class="fi-ta-approving-persons-panel"
                x-cloak
                x-show="open"
                x-on:click.outside="close()"
                x-on:click.stop
            >
                <input
                    type="search"
                    class="fi-input"
                    placeholder="Search users"
                    x-model="search"
                    x-on:keydown.escape.prevent="close()"
                >

                <div class="fi-ta-approving-persons-options">
                    <template x-for="option in filtered()" :key="option.id">
                        <label class="fi-ta-approving-persons-option">
                            <input
                                type="checkbox"
                                x-bind:checked="selected.includes(option.id)"
                                x-on:change="toggleUser(option.id)"
                            >
                            <span x-text="option.name"></span>
                        </label>
                    </template>

                    <p class="fi-ta-approving-persons-empty" x-show="filtered().length === 0">No users found</p>
                </div>
            </div>
        </div>

        <?php return (string) ob_get_clean();
    }
}
