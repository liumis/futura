@php
    /** @var \App\Filament\Admin\Pages\StockSettings $this */
    $tabs = [
        'shipping' => [
            'label' => 'Shipping',
            'icon' => 'heroicon-o-truck',
        ],
        'warehouse' => [
            'label' => 'Warehouse',
            'icon' => 'heroicon-o-building-storefront',
        ],
    ];
@endphp

<x-filament-panels::page>
    <div class="ss-stock-settings ss-integrations space-y-6">
        <nav class="fi-tabs" role="tablist" aria-label="Stock settings">
            @foreach ($tabs as $key => $tab)
                <button
                    type="button"
                    role="tab"
                    wire:click="$set('activeTab', '{{ $key }}')"
                    aria-selected="{{ $this->activeTab === $key ? 'true' : 'false' }}"
                    @class([
                        'fi-tabs-item',
                        'fi-active' => $this->activeTab === $key,
                    ])
                >
                    <x-filament::icon
                        :icon="$tab['icon']"
                        class="fi-icon fi-size-md"
                    />
                    <span class="fi-tabs-item-label">{{ $tab['label'] }}</span>
                </button>
            @endforeach
        </nav>

        {{ $this->table }}
    </div>
</x-filament-panels::page>
