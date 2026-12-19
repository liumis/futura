<?php

namespace App\Filament\Admin\Tables\Columns;

use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Document;
use App\Models\User;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Facades\FilamentAsset;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Concerns\CanBeValidated;
use Filament\Tables\Columns\Concerns\CanUpdateState;
use Filament\Tables\Columns\Contracts\Editable;
use Illuminate\Support\Js;
use Livewire\Component;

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

        if ($this->isDisabled()) {
            $label = $record instanceof Document
                ? $record->approvingPersonsLabel()
                : '—';

            $attributes = $this->getExtraAttributeBag()
                ->class(['fi-ta-approving-persons', 'fi-ta-approving-persons-locked']);

            ob_start(); ?>

            <div <?= $attributes->toHtml() ?>>
                <span><?= e($label !== '' ? $label : '—') ?></span>
            </div>

            <?php return (string) ob_get_clean();
        }

        $jsOptions = [];
        $initialLabels = [];
        $selectedValues = [];

        foreach ($options as $id => $label) {
            $jsOptions[] = [
                'label' => (string) $label,
                'value' => (string) $id,
                'isDisabled' => false,
            ];
        }

        foreach ($selected as $id) {
            if ($id <= 0) {
                continue;
            }

            $selectedValues[] = (string) $id;

            if (array_key_exists($id, $options)) {
                $initialLabels[] = [
                    'label' => (string) $options[$id],
                    'value' => (string) $id,
                ];
            }
        }

        $name = $this->getName();
        $recordKey = $this->getRecordKey();
        $livewire = $this->getLivewire();
        $livewireId = $livewire instanceof Component ? $livewire->getId() : '';
        $placeholder = __('filament-forms::components.select.placeholder');

        $attributes = $this->getExtraAttributeBag()
            ->class(['fi-ta-approving-persons', 'fi-select-input'])
            ->merge([
                'wire:ignore' => true,
                'wire:key' => 'approving-persons-'.$recordKey.'-'.implode('-', $selectedValues),
                'x-load' => true,
                'x-load-src' => FilamentAsset::getAlpineComponentSrc('select', 'filament/forms'),
                'x-data' => 'selectFormComponent({
                    canOptionLabelsWrap: true,
                    canSelectPlaceholder: true,
                    getOptionLabelUsing: async () => null,
                    getOptionLabelsUsing: async () => '.Js::from($initialLabels).',
                    getOptionsUsing: async () => '.Js::from($jsOptions).',
                    getSearchResultsUsing: async () => '.Js::from($jsOptions).',
                    hasDynamicOptions: false,
                    hasDynamicSearchResults: false,
                    hasInitialNoOptionsMessage: false,
                    initialOptionLabel: null,
                    initialOptionLabels: '.Js::from($initialLabels).',
                    initialState: '.Js::from($selectedValues).',
                    isAutofocused: false,
                    isDisabled: false,
                    isHtmlAllowed: false,
                    isMultiple: true,
                    isReorderable: false,
                    isSearchable: true,
                    livewireId: '.Js::from($livewireId).',
                    loadingMessage: '.Js::from(__('filament-forms::components.select.loading_message')).',
                    maxItems: null,
                    maxItemsMessage: null,
                    noOptionsMessage: '.Js::from(__('filament-forms::components.select.no_options_message')).',
                    noSearchResultsMessage: '.Js::from(__('filament-forms::components.select.no_search_results_message')).',
                    options: '.Js::from($jsOptions).',
                    optionsLimit: null,
                    placeholder: '.Js::from($placeholder).',
                    position: null,
                    searchDebounce: 300,
                    searchingMessage: '.Js::from(__('filament-forms::components.select.searching_message')).',
                    searchPrompt: '.Js::from(__('filament-forms::components.select.search_prompt')).',
                    searchableOptionFields: [\'label\'],
                    state: '.Js::from($selectedValues).',
                    statePath: null,
                })',
                'x-init' => '$el.dataset.saved = JSON.stringify('.Js::from($selectedValues).'); $el.dataset.saving = \'0\'; $watch(\'state\', async (value) => { const next = (Array.isArray(value) ? value : []).map((item) => String(item)); const key = JSON.stringify(next); if ($el.dataset.saving === \'1\' || key === $el.dataset.saved) { return; } $el.dataset.saving = \'1\'; try { const response = await $wire.updateTableColumnState('.Js::from($name).', '.Js::from($recordKey).', next); const saved = Array.isArray(response) ? response.map((item) => String(item)) : next; $el.dataset.saved = JSON.stringify(saved); state = saved; } finally { $el.dataset.saving = \'0\'; } })',
            ], escape: false);

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <div x-ref="select"></div>
        </div>

        <?php return (string) ob_get_clean();
    }
}
