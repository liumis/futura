<x-filament-panels::page>
    <style>
        .dash-board {
            color: #23262A;
            font-family: 'Jost', sans-serif;
            font-weight: 400;
        }
        .dash-board .mono,
        .dash-col__title,
        .dash-col__count,
        .dash-row__meta,
        .dash-row__badge,
        .dash-col__empty,
        .dash-col__footer a,
        .dash-col__footer button {
            font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
            letter-spacing: 0.16em; /* Darbai_6 .mono / section h2 */
            text-transform: uppercase;
        }
        .dash-board-cols {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 20px; /* Darbai_6 .col gap */
            align-items: start;
            overflow-x: visible;
            padding-bottom: 4px;
        }
        @media (max-width: 1180px) {
            .dash-board-cols {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        @media (max-width: 720px) {
            .dash-board-cols {
                grid-template-columns: minmax(0, 1fr);
            }
        }
        .dash-col {
            display: flex;
            min-width: 0;
            width: 100%;
            flex-direction: column;
            height: fit-content;
            border: 1px solid #DDDED9;
            background-color: #FFFFFF;
            padding: 10px 12px 10px; /* denser than Darbai 12/16/14 for notebook height */
        }
        .dash-col__header {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px;
            border-bottom: 1px solid #23262A;
            padding: 0 0 5px;
            margin-bottom: 2px;
            position: relative;
        }
        .dash-col__header::after {
            content: '';
            position: absolute;
            left: 0;
            bottom: -3px;
            width: 42px;
            border-bottom: 2px solid #222222;
        }
        .dash-col__title {
            font-size: 10px;
            font-weight: 400;
            color: #6B6B6B;
        }
        .dash-col__count {
            font-size: 9px;
            font-weight: 400;
            color: #6B6B6B;
        }
        .dash-col__header-actions {
            display: inline-flex;
            align-items: center;
            gap: 10px;
        }
        .dash-col__header-btn {
            font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
            font-size: 9px;
            font-weight: 400;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: #FFFFFF;
            background: #111111;
            border: 1px solid #111111;
            padding: 4px 10px;
            cursor: pointer;
            line-height: 1.2;
        }
        .dash-col__header-btn:hover {
            color: #FFFFFF;
            background: #222222;
            border-color: #222222;
        }
        .dash-col__body {
            display: flex;
            flex: 0 1 auto;
            flex-direction: column;
            min-height: 0;
            /* Long lists scroll; short ones stay content-height (no empty stretch). */
            max-height: min(34rem, 70vh);
            overflow-y: auto;
        }
        .dash-row {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 8px;
            border-bottom: 1px solid #EDEEEA; /* Darbai_6 .item */
            padding: 7px 0; /* Darbai_6 table cells */
            text-decoration: none;
            color: inherit;
            cursor: pointer;
        }
        .dash-row:hover {
            background-color: #FFFFFF;
        }
        .dash-row__main {
            min-width: 0;
            flex: 1;
        }
        .dash-row__title {
            font-size: 13px; /* Darbai_6 item / cell */
            font-weight: 500;
            color: #23262A;
            line-height: 1.35;
            text-transform: uppercase;
            overflow-wrap: anywhere;
        }
        .dash-row__note {
            margin-top: 1px;
            font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
            font-size: 11px; /* Darbai_6 .note */
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: #8E9095;
            line-height: 1.35;
            overflow-wrap: anywhere;
        }
        .dash-row__side {
            display: flex;
            flex-shrink: 0;
            flex-direction: column;
            align-items: flex-end;
            gap: 4px;
            padding-top: 2px;
        }
        .dash-row__side-top {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .dash-row__meta {
            font-size: 8px;
            letter-spacing: 0.12em;
            color: #6B6B6B;
            white-space: nowrap;
        }
        .dash-row__badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 8px;
            letter-spacing: 0.12em;
            color: #6B6B6B;
            white-space: nowrap;
        }
        .dash-row__badge-mark {
            display: inline-flex;
            width: 12px;
            height: 12px;
            align-items: center;
            justify-content: center;
            border: 1px solid currentColor;
            border-radius: 999px;
            font-size: 8px;
            line-height: 1;
            font-weight: 500;
        }
        .dash-row--late .dash-row__title,
        .dash-row--late .dash-row__note,
        .dash-row--late .dash-row__meta,
        .dash-row--late .dash-row__badge {
            color: #222222;
            font-weight: 500;
        }
        .dash-row--late .dash-row__badge-mark {
            color: #EB8027;
            border-color: #EB8027;
        }
        .dash-row__status {
            font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
            font-size: 8px;
            font-weight: 500;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: #222222;
            white-space: nowrap;
        }
        .dash-row--pending .dash-row__status::before {
            content: '';
            display: inline-block;
            width: 5px;
            height: 5px;
            margin-right: 6px;
            border-radius: 999px;
            background: #EB8027;
            vertical-align: middle;
        }
        .dash-row--alert .dash-row__title,
        .dash-row--alert .dash-row__note,
        .dash-row--alert .dash-row__badge {
            color: #222222;
            font-weight: 500;
        }
        .dash-row--alert .dash-row__badge-mark {
            color: #EB8027;
            border-color: #EB8027;
        }
        .dash-row--soon .dash-row__badge {
            color: #6B6B6B;
        }
        .dash-col__empty {
            padding: 14px 0;
            text-align: center;
            font-size: 9px;
            color: #8E9095;
        }
        .dash-col__footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-top: 6px;
            padding-top: 6px;
            border-top: 1px solid #EDEEEA;
        }
        .dash-col__footer a,
        .dash-col__footer button {
            font-size: 9px;
            color: #6B6B6B;
            text-decoration: none;
            background: none;
            border: none;
            padding: 0;
            cursor: pointer;
            font-family: inherit;
            letter-spacing: inherit;
            text-transform: inherit;
        }
        .dash-col__footer a:hover,
        .dash-col__footer button:hover {
            color: #222222;
        }
        .dash-col--stack {
            padding: 0;
            gap: 8px;
            overflow: visible;
            border: none;
            background: transparent;
        }
        .dash-stack-block {
            display: flex;
            flex: 0 0 auto;
            flex-direction: column;
            height: fit-content;
            margin-top: 8px;
            padding: 10px 12px 10px;
            border: 1px solid #DDDED9;
            background-color: var(--dash-block-bg, #FFFFFF);
        }
        .dash-stack-block:first-child {
            margin-top: 0;
        }
        .dash-stack-block.is-collapsed {
            flex: 0 0 auto;
        }
        .dash-stack-block.is-collapsed .dash-col__body,
        .dash-stack-block.is-collapsed .dash-col__footer {
            display: none;
        }
        .dash-col__collapse {
            font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
            font-size: 12px;
            font-weight: 400;
            line-height: 1;
            color: #6B6B6B;
            background: transparent;
            border: 1px solid #C9C9C9;
            width: 22px;
            height: 22px;
            padding: 0;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .dash-col__collapse:hover {
            color: #222222;
            border-color: #222222;
        }
        .dash-layout-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 8px;
        }
        .dash-layout-bar__hint {
            margin: 0;
            color: #6B6B6B;
            font-size: 11px;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }
        .dash-layout-bar__actions {
            display: inline-flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .dash-layout-btn {
            font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
            font-size: 10px;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: #222222;
            background: #FFFFFF;
            border: 1px solid #C9C9C9;
            padding: 6px 12px;
            cursor: pointer;
            line-height: 1.2;
        }
        .dash-layout-btn:hover {
            border-color: #222222;
        }
        .dash-layout-btn--primary {
            color: #FFFFFF;
            background: #111111;
            border-color: #111111;
        }
        .dash-layout-btn--primary:hover {
            background: #222222;
            border-color: #222222;
        }
        .dash-layout-editor {
            margin-bottom: 18px;
            padding: 14px 16px;
            border: 1px solid #C9C9C9;
            background: #FFFFFF;
        }
        .dash-layout-editor__columns {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            padding-bottom: 4px;
            align-items: start;
        }
        @media (max-width: 1180px) {
            .dash-layout-editor__columns {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        @media (max-width: 720px) {
            .dash-layout-editor__columns {
                grid-template-columns: minmax(0, 1fr);
            }
        }
        .dash-layout-col {
            min-width: 0;
            width: 100%;
            border: 1px dashed #C9C9C9;
            background: #FAFAFA;
            padding: 10px;
        }
        .dash-layout-col__head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 8px;
            font-size: 10px;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: #6B6B6B;
        }
        .dash-layout-col__handle {
            cursor: grab;
            color: #9A9A9A;
            user-select: none;
        }
        .dash-layout-list {
            list-style: none;
            margin: 0;
            padding: 0;
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-height: 36px;
        }
        .dash-layout-item {
            display: flex;
            align-items: center;
            gap: 8px;
            background: #FFFFFF;
            border: 1px solid #E5E5E5;
            padding: 8px 10px;
            font-size: 12px;
            color: #222222;
            text-transform: uppercase;
            letter-spacing: 0.06em;
        }
        .dash-layout-item--ghost {
            opacity: 0.45;
        }
        .dash-layout-item__handle {
            cursor: grab;
            color: #9A9A9A;
            user-select: none;
        }
        .dash-layout-item__label {
            flex: 1;
            min-width: 0;
        }
        .dash-layout-item__chip {
            font-size: 9px;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            border: 1px solid #C9C9C9;
            background: #FFFFFF;
            color: #6B6B6B;
            padding: 3px 6px;
            cursor: pointer;
        }
        .dash-layout-item__chip.is-open {
            color: #222222;
            border-color: #222222;
        }
        .dash-layout-item__limit {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            flex-shrink: 0;
            font-size: 10px;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: #6B6B6B;
        }
        .dash-layout-item__limit input {
            width: 44px;
            height: 22px;
            border: 1px solid #C9C9C9;
            background: #FFFFFF;
            color: #222222;
            font: inherit;
            font-size: 12px;
            text-align: center;
            padding: 0 4px;
        }
        .dash-layout-item__colors {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            flex-shrink: 0;
        }
        .dash-layout-item__swatch {
            width: 14px;
            height: 14px;
            border: 1px solid #C9C9C9;
            padding: 0;
            cursor: pointer;
            border-radius: 0;
        }
        .dash-layout-item__swatch.is-active {
            border-color: #222222;
            box-shadow: inset 0 0 0 1px #FFFFFF;
        }
        .dash-layout-item__color {
            width: 22px;
            height: 22px;
            padding: 0;
            border: 1px solid #C9C9C9;
            background: #FFFFFF;
            cursor: pointer;
        }
        .dash-layout-item__color::-webkit-color-swatch-wrapper {
            padding: 2px;
        }
        .dash-layout-item__color::-webkit-color-swatch {
            border: none;
        }
        .dash-layout-item__color::-moz-color-swatch {
            border: none;
        }
        .dash-stack-block .dash-col__body {
            flex: 1;
        }
        .dash-stack-block .dash-col__footer {
            margin-top: 8px;
        }
        .dash-row__archive {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 2px 6px;
            border: 1px solid #C9C9C9;
            background: #FFFFFF;
            color: #6B6B6B;
            font-size: 9px;
            font-family: inherit;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            cursor: pointer;
            line-height: 1.2;
        }
        .dash-row__archive:hover {
            color: #222222;
            border-color: #222222;
        }
        .dash-row__dismiss {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 18px;
            height: 18px;
            padding: 0;
            border: 1px solid #C9C9C9;
            background: #ffffff;
            color: #222222;
            font-size: 14px;
            font-family: inherit;
            font-weight: 500;
            line-height: 1;
            cursor: pointer;
            flex-shrink: 0;
        }
        .dash-row__dismiss:hover {
            border-color: #222222;
            background: #F2F2F2;
            color: #222222;
        }
        .dash-row__badge--viewed {
            color: #6B6B6B;
        }
        .dash-row--viewed .dash-row__title,
        .dash-row--viewed .dash-row__note,
        .dash-row--viewed .dash-row__meta {
            color: #6B6B6B;
        }
        .dash-balance-warnings {
            margin-bottom: 16px;
            border: 1px solid #C9C9C9;
            border-left: 3px solid #EB8027;
            background: #F2F2F2;
            padding: 12px 16px;
        }
        .dash-balance-warnings__title {
            font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
            font-size: 10px;
            font-weight: 500;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: #222222;
            margin-bottom: 8px;
        }
        .dash-balance-warnings__list {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .dash-balance-warnings__item {
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px 16px;
            text-decoration: none;
            color: #222222;
            border-bottom: 1px solid #C9C9C9;
            padding-bottom: 6px;
        }
        .dash-balance-warnings__item:last-child {
            border-bottom: none;
            padding-bottom: 0;
        }
        .dash-balance-warnings__item:hover {
            color: #222222;
        }
        .dash-balance-warnings__month {
            font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
            font-size: 11px;
            letter-spacing: 0.08em;
            text-transform: uppercase;
        }
        .dash-balance-warnings__meta {
            font-size: 12px;
            color: #6B6B6B;
        }
        .dash-balance-warnings__diff {
            font-family: 'Jost', ui-sans-serif, system-ui, sans-serif;
            font-size: 11px;
            letter-spacing: 0.06em;
            color: #222222;
            white-space: nowrap;
        }
    </style>

    @php
        $missingApprovals = $this->getMissingApprovals();
        $newDocuments = $this->getNewDocuments();
        $tasks = $this->getTasks();
        $notes = $this->getNotes();
        $cargos = $this->getIncomingCargos();
        $contacts = $this->getUpcomingContacts();
        $lastContacts = $this->getLastContacts();
        $neverContacts = $this->getNewNeverContactedContacts();
        $orders = $this->getNewOrders();
        $reservations = $this->getNewReservations();
        $notifications = $this->getNotifications();
        $regularPayments = $this->getRegularPayments();
        $myLatePayments = $this->getMyLatePayments();
        $customerLatePayments = $this->getCustomerLatePayments();
        $stock = $this->getStockAlerts();
        $unbalancedMonths = $this->getUnbalancedMonths();
        $canDocuments = $this->canSeeModule(\App\Enums\AdminModule::Documents);
        $canTasks = $this->canSeeModule(\App\Enums\AdminModule::Tasks);
        $canCargos = $this->canSeeModule(\App\Enums\AdminModule::WarehouseShipping);
        $canContacts = $this->canSeeModule(\App\Enums\AdminModule::Contacts);
        $canOrders = $this->canSeeModule(\App\Enums\AdminModule::Orders);
        $canPayments = $this->canSeeFinancesPayments();
        $canStock = $canCargos
            || $this->canSeeModule(\App\Enums\AdminModule::Reports)
            || $this->canSeeModule(\App\Enums\AdminModule::Catalog);
        $dashboardColumns = $this->dashboardColumns !== []
            ? $this->dashboardColumns
            : \App\Services\DashboardLayout::defaults();
        $collapsedBlocks = $this->collapsedBlocksMap();
        $blockBackgrounds = $this->backgroundBlocksMap();
        $blockLabels = \App\Services\DashboardLayout::blockLabels();
        $backgroundPresets = \App\Services\DashboardLayout::backgroundPresets();
    @endphp

    <div class="dash-board">
        @if ($unbalancedMonths->isNotEmpty())
            <div class="dash-balance-warnings" role="status">
                <div class="dash-balance-warnings__title">Unbalanced months (debit vs credit)</div>
                <div class="dash-balance-warnings__list">
                    @foreach ($unbalancedMonths as $row)
                        <a href="{{ $row['url'] }}" class="dash-balance-warnings__item">
                            <div>
                                <div class="dash-balance-warnings__month">{{ $row['title'] }}</div>
                                <div class="dash-balance-warnings__meta">
                                    @if ($row['kind'] === 'own_account')
                                        Own-account transfers · debit {{ $this->formatMoney($row['debit']) }} · credit {{ $this->formatMoney($row['credit']) }}
                                    @else
                                        Invoice journals · debit {{ $this->formatMoney($row['debit']) }} · credit {{ $this->formatMoney($row['credit']) }}
                                    @endif
                                </div>
                            </div>
                            <div class="dash-balance-warnings__diff">Δ {{ $row['difference_label'] }}</div>
                        </a>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="dash-layout-bar">
            <p class="dash-layout-bar__hint">
                @if ($this->customizingDashboard)
                    Drag columns and blocks (max {{ \App\Services\DashboardLayout::MAX_COLUMNS }} columns). Set rows shown, opened/collapsed, and background per block.
                @else
                    Layout is personal — reorder, set row counts, collapse, and tint blocks for yourself.
                @endif
            </p>
            <div class="dash-layout-bar__actions">
                @if ($this->customizingDashboard)
                    @if (count($this->dashboardColumns) < \App\Services\DashboardLayout::MAX_COLUMNS)
                        <button type="button" class="dash-layout-btn" wire:click="addDashboardColumn">Add column</button>
                    @endif
                    <button type="button" class="dash-layout-btn" wire:click="resetDashboardLayout" wire:confirm="Reset dashboard layout to default?">Reset</button>
                    <button type="button" class="dash-layout-btn" wire:click="toggleCustomizingDashboard">Cancel</button>
                    <button type="button" class="dash-layout-btn dash-layout-btn--primary" wire:click="saveDashboardLayout">Save layout</button>
                @else
                    <button type="button" class="dash-layout-btn" wire:click="toggleCustomizingDashboard">Customize layout</button>
                @endif
            </div>
        </div>

        @if ($this->customizingDashboard)
            <div
                class="dash-layout-editor"
                x-data="ssDashLayout(@js($dashboardColumns))"
                x-on:livewire:navigated.window="reinit()"
                wire:ignore
            >
                <div class="dash-layout-editor__columns" x-ref="columns">
                    <template x-for="(column, colIndex) in columns" :key="column.id">
                        <section class="dash-layout-col" :data-column-id="column.id">
                            <header class="dash-layout-col__head">
                                <span class="dash-layout-col__handle" title="Drag column">⋮⋮</span>
                                <span x-text="'Column ' + (colIndex + 1)"></span>
                            </header>
                            <ul class="dash-layout-list" :data-column-id="column.id">
                                <template x-for="block in column.blocks" :key="block.id">
                                    <li
                                        class="dash-layout-item"
                                        :data-block-id="block.id"
                                        :style="block.background ? ('--dash-block-bg: ' + block.background) : null"
                                        style="background-color: var(--dash-block-bg, #FFFFFF)"
                                    >
                                        <span class="dash-layout-item__handle" title="Drag">⋮⋮</span>
                                        <span class="dash-layout-item__label" x-text="labels[block.id] || block.id"></span>
                                        <label class="dash-layout-item__limit" title="Rows shown before View more">
                                            <span>Rows</span>
                                            <input
                                                type="number"
                                                min="{{ \App\Services\DashboardLayout::MIN_LIMIT }}"
                                                max="{{ \App\Services\DashboardLayout::MAX_LIMIT }}"
                                                :value="block.limit"
                                                x-on:change="setLimit(block.id, $event.target.value)"
                                                aria-label="Rows to show"
                                            >
                                        </label>
                                        <div class="dash-layout-item__colors" title="Block background">
                                            <template x-for="preset in presets" :key="preset">
                                                <button
                                                    type="button"
                                                    class="dash-layout-item__swatch"
                                                    :class="{ 'is-active': (block.background || '#FFFFFF').toUpperCase() === preset }"
                                                    :style="'background-color: ' + preset"
                                                    x-on:click="setBackground(block.id, preset === '#FFFFFF' ? null : preset)"
                                                    :aria-label="'Background ' + preset"
                                                ></button>
                                            </template>
                                            <input
                                                type="color"
                                                class="dash-layout-item__color"
                                                :value="block.background || '#FFFFFF'"
                                                x-on:input="setBackground(block.id, $event.target.value)"
                                                aria-label="Custom background"
                                            >
                                        </div>
                                        <button
                                            type="button"
                                            class="dash-layout-item__chip"
                                            :class="{ 'is-open': !block.collapsed }"
                                            x-on:click="toggleCollapsed(block.id)"
                                            x-text="block.collapsed ? 'Collapsed' : 'Opened'"
                                        ></button>
                                    </li>
                                </template>
                            </ul>
                        </section>
                    </template>
                </div>
            </div>
        @endif

        <div class="dash-board-cols">
            @foreach ($dashboardColumns as $column)
                @continue(empty($column['blocks']))
                <section class="dash-col dash-col--stack" data-dash-column="{{ $column['id'] }}">
                    @foreach ($column['blocks'] as $block)
                        @includeIf('filament.admin.pages.dashboard.blocks.'.$block['id'], [
                            'collapsedBlocks' => $collapsedBlocks,
                            'blockBackgrounds' => $blockBackgrounds,
                        ])
                    @endforeach
                </section>
            @endforeach
        </div>
    </div>

    <script>
        if (!window.__ssDashLayoutRegistered) {
            window.__ssDashLayoutRegistered = true;
            document.addEventListener('alpine:init', () => {
                Alpine.data('ssDashLayout', (initialColumns) => ({
                    columns: Array.isArray(initialColumns) ? initialColumns : [],
                    labels: @js($blockLabels),
                    presets: @js($backgroundPresets),
                    sortables: [],
                    init() {
                        this.$watch('$wire.dashboardColumns', (value) => {
                            this.columns = Array.isArray(value) ? value : [];
                            this.$nextTick(() => this.initSortable());
                        });
                        this.$nextTick(() => this.initSortable());
                    },
                    reinit() {
                        this.columns = this.$wire.dashboardColumns || [];
                        this.$nextTick(() => this.initSortable());
                    },
                    toggleCollapsed(blockId) {
                        const next = (this.columns || []).map((column) => ({
                            ...column,
                            blocks: (column.blocks || []).map((block) => {
                                if (block.id !== blockId) {
                                    return block;
                                }
                                return { ...block, collapsed: !block.collapsed };
                            }),
                        }));
                        this.columns = next;
                        this.$wire.set('dashboardColumns', next);
                    },
                    setBackground(blockId, color) {
                        const normalized = (!color || String(color).toUpperCase() === '#FFFFFF')
                            ? null
                            : String(color).toUpperCase();
                        const next = (this.columns || []).map((column) => ({
                            ...column,
                            blocks: (column.blocks || []).map((block) => {
                                if (block.id !== blockId) {
                                    return block;
                                }
                                return { ...block, background: normalized };
                            }),
                        }));
                        this.columns = next;
                        this.$wire.set('dashboardColumns', next);
                    },
                    setLimit(blockId, value) {
                        const min = {{ \App\Services\DashboardLayout::MIN_LIMIT }};
                        const max = {{ \App\Services\DashboardLayout::MAX_LIMIT }};
                        let limit = parseInt(value, 10);
                        if (!Number.isFinite(limit)) {
                            return;
                        }
                        limit = Math.max(min, Math.min(max, limit));
                        const next = (this.columns || []).map((column) => ({
                            ...column,
                            blocks: (column.blocks || []).map((block) => {
                                if (block.id !== blockId) {
                                    return block;
                                }
                                return { ...block, limit };
                            }),
                        }));
                        this.columns = next;
                        this.$wire.set('dashboardColumns', next);
                    },
                    destroySortable() {
                        (this.sortables || []).forEach((sortable) => sortable.destroy());
                        this.sortables = [];
                    },
                    initSortable() {
                        if (typeof Sortable === 'undefined') {
                            setTimeout(() => this.initSortable(), 100);
                            return;
                        }

                        this.destroySortable();

                        if (this.$refs.columns) {
                            this.sortables.push(Sortable.create(this.$refs.columns, {
                                animation: 150,
                                draggable: '.dash-layout-col',
                                handle: '.dash-layout-col__handle',
                                ghostClass: 'dash-layout-item--ghost',
                                onEnd: () => this.syncOrder(),
                            }));
                        }

                        this.$el.querySelectorAll('.dash-layout-list').forEach((list) => {
                            this.sortables.push(Sortable.create(list, {
                                group: {
                                    name: 'ss-dash-blocks',
                                    pull: true,
                                    put: true,
                                },
                                animation: 150,
                                draggable: '.dash-layout-item',
                                handle: '.dash-layout-item__handle',
                                ghostClass: 'dash-layout-item--ghost',
                                onEnd: () => this.syncOrder(),
                            }));
                        });
                    },
                    syncOrder() {
                        const payload = [];
                        this.$el.querySelectorAll('.dash-layout-col').forEach((section) => {
                            const id = section.getAttribute('data-column-id') || '';
                            const blocks = Array.from(section.querySelectorAll('.dash-layout-item'))
                                .map((el) => el.getAttribute('data-block-id'))
                                .filter(Boolean);
                            payload.push({ id, blocks });
                        });
                        this.$wire.reorderDashboardFromClient(payload);
                    },
                }));
            });
        }
    </script>
</x-filament-panels::page>
