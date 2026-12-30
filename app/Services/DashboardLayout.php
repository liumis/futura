<?php

namespace App\Services;

use App\Models\User;

class DashboardLayout
{
    public const MAX_COLUMNS = 3;

    /**
     * Bump when the shared starter layout (order / colors / limits) changes.
     * Users below this version see the new defaults until they customize & save.
     */
    public const LAYOUT_VERSION = 5;

    public const BLOCK_MISSING_APPROVALS = 'missing_approvals';

    public const BLOCK_NEW_DOCUMENTS = 'new_documents';

    public const BLOCK_TASKS = 'tasks';

    public const BLOCK_NOTES = 'notes';

    public const BLOCK_CARGOS = 'cargos';

    public const BLOCK_CONTACTS = 'contacts';

    public const BLOCK_LAST_CONTACTS = 'last_contacts';

    public const BLOCK_NEVER_CONTACTS = 'never_contacts';

    public const BLOCK_ORDERS = 'orders';

    public const BLOCK_RESERVATIONS = 'reservations';

    public const BLOCK_NOTIFICATIONS = 'notifications';

    public const BLOCK_REGULAR_PAYMENTS = 'regular_payments';

    public const BLOCK_MY_LATE_PAYMENTS = 'my_late_payments';

    public const BLOCK_CUSTOMER_LATE_PAYMENTS = 'customer_late_payments';

    public const BLOCK_STOCK_ALERTS = 'stock_alerts';

    public const DEFAULT_BACKGROUND = '#FFFFFF';

    public const MIN_LIMIT = 3;

    public const MAX_LIMIT = 50;

    public const DEFAULT_LIMIT = 8;

    /**
     * Soft but readable washes for the color picker (white first, then by hue).
     *
     * @return list<string>
     */
    public static function backgroundPresets(): array
    {
        return [
            '#FFFFFF',
            '#F5E6D3', // warm amber — attention / approvals
            '#F5EFDA', // paper — notes / stock
            '#E6F0E5', // sage — CRM follow-up
            '#E3F0EC', // teal — logistics
            '#E4EDF7', // steel blue — tasks
            '#E5EAF5', // indigo — orders
            '#EDE8F4', // violet — notifications
            '#F3E9E3', // peach — new leads
            '#F5E4E6', // rose — money risk
            '#ECEAF0', // cool gray — history
        ];
    }

    /**
     * Semantic starting colors for the shared starter layout.
     *
     * @return array<string, string>
     */
    public static function defaultBackgrounds(): array
    {
        return [
            self::BLOCK_MISSING_APPROVALS => '#F5E6D3', // amber — needs attention
            self::BLOCK_NEW_DOCUMENTS => '#E8EEF5', // cool blue — fresh files
            self::BLOCK_TASKS => '#E4EDF7', // steel — work queue
            self::BLOCK_NOTES => '#F5EFDA', // paper — scratchpad
            self::BLOCK_CARGOS => '#E3F0EC', // teal — inbound logistics
            self::BLOCK_CONTACTS => '#E6F0E5', // sage — due outreach
            self::BLOCK_NEVER_CONTACTS => '#F3E9E3', // peach — fresh leads
            self::BLOCK_LAST_CONTACTS => '#ECEAF0', // gray — history
            self::BLOCK_NOTIFICATIONS => '#EDE8F4', // violet — alerts
            self::BLOCK_ORDERS => '#E5EAF5', // indigo — sales
            self::BLOCK_RESERVATIONS => '#E5EAF5', // indigo — sales holds
            self::BLOCK_STOCK_ALERTS => '#F5EFDA', // paper — warehouse
            self::BLOCK_REGULAR_PAYMENTS => '#F5E4E6', // rose — upcoming payables
            self::BLOCK_MY_LATE_PAYMENTS => '#F5E4E6', // rose — payables
            self::BLOCK_CUSTOMER_LATE_PAYMENTS => '#F5E6D3', // amber — receivables
        ];
    }

    public static function defaultBackgroundFor(string $blockId): ?string
    {
        return self::normalizeBackground(self::defaultBackgrounds()[$blockId] ?? null);
    }

    /**
     * Default row count per block (tuned for a calm first viewport).
     *
     * @return array<string, int>
     */
    public static function defaultLimits(): array
    {
        return [
            self::BLOCK_MISSING_APPROVALS => 5,
            self::BLOCK_NEW_DOCUMENTS => 8,
            self::BLOCK_TASKS => 8,
            self::BLOCK_NOTES => 5,
            self::BLOCK_CARGOS => 5,
            self::BLOCK_CONTACTS => 5,
            self::BLOCK_NEVER_CONTACTS => 6,
            self::BLOCK_LAST_CONTACTS => 6,
            self::BLOCK_NOTIFICATIONS => 8,
            self::BLOCK_ORDERS => 8,
            self::BLOCK_RESERVATIONS => 8,
            self::BLOCK_STOCK_ALERTS => 5,
            self::BLOCK_REGULAR_PAYMENTS => 5,
            self::BLOCK_MY_LATE_PAYMENTS => 5,
            self::BLOCK_CUSTOMER_LATE_PAYMENTS => 5,
        ];
    }

    public static function defaultLimitFor(string $blockId): int
    {
        return self::defaultLimits()[$blockId] ?? self::DEFAULT_LIMIT;
    }

    public static function normalizeLimit(mixed $limit, string $blockId): int
    {
        if (! is_numeric($limit)) {
            return self::defaultLimitFor($blockId);
        }

        return max(self::MIN_LIMIT, min(self::MAX_LIMIT, (int) $limit));
    }

    /**
     * Canonical block order (matches the starter layout left → right, top → bottom).
     *
     * @return list<string>
     */
    public static function blockIds(): array
    {
        return [
            self::BLOCK_MISSING_APPROVALS,
            self::BLOCK_NEW_DOCUMENTS,
            self::BLOCK_TASKS,
            self::BLOCK_NOTES,
            self::BLOCK_CARGOS,
            self::BLOCK_CONTACTS,
            self::BLOCK_NEVER_CONTACTS,
            self::BLOCK_LAST_CONTACTS,
            self::BLOCK_NOTIFICATIONS,
            self::BLOCK_ORDERS,
            self::BLOCK_RESERVATIONS,
            self::BLOCK_STOCK_ALERTS,
            self::BLOCK_REGULAR_PAYMENTS,
            self::BLOCK_MY_LATE_PAYMENTS,
            self::BLOCK_CUSTOMER_LATE_PAYMENTS,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function blockLabels(): array
    {
        return [
            self::BLOCK_MISSING_APPROVALS => 'Missing approvals',
            self::BLOCK_NEW_DOCUMENTS => 'New documents',
            self::BLOCK_TASKS => 'Tasks',
            self::BLOCK_NOTES => 'Notes',
            self::BLOCK_CARGOS => 'Incoming cargos',
            self::BLOCK_CONTACTS => 'Upcoming contact',
            self::BLOCK_LAST_CONTACTS => 'Last contacts',
            self::BLOCK_NEVER_CONTACTS => 'New and never contacted',
            self::BLOCK_ORDERS => 'Orders',
            self::BLOCK_RESERVATIONS => 'Reservations',
            self::BLOCK_NOTIFICATIONS => 'Notifications',
            self::BLOCK_REGULAR_PAYMENTS => 'Regular payments',
            self::BLOCK_MY_LATE_PAYMENTS => 'My late payments',
            self::BLOCK_CUSTOMER_LATE_PAYMENTS => 'Customer late payments',
            self::BLOCK_STOCK_ALERTS => 'Stock alerts',
        ];
    }

    /**
     * Shared starter layout for every user (3 columns, MacBook / ~1280–1440px).
     * Left = personal work, center = logistics/CRM, right = sales + alerts.
     *
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string, limit: int}>}>
     */
    public static function defaults(): array
    {
        return [
            [
                'id' => 'ops',
                'blocks' => [
                    self::defaultBlock(self::BLOCK_MISSING_APPROVALS, background: self::defaultBackgroundFor(self::BLOCK_MISSING_APPROVALS)),
                    self::defaultBlock(self::BLOCK_NEW_DOCUMENTS, background: self::defaultBackgroundFor(self::BLOCK_NEW_DOCUMENTS)),
                    self::defaultBlock(self::BLOCK_TASKS, background: self::defaultBackgroundFor(self::BLOCK_TASKS)),
                    self::defaultBlock(self::BLOCK_NOTES, background: self::defaultBackgroundFor(self::BLOCK_NOTES)),
                ],
            ],
            [
                'id' => 'pipeline',
                'blocks' => [
                    self::defaultBlock(self::BLOCK_CARGOS, background: self::defaultBackgroundFor(self::BLOCK_CARGOS)),
                    self::defaultBlock(self::BLOCK_CONTACTS, background: self::defaultBackgroundFor(self::BLOCK_CONTACTS)),
                    self::defaultBlock(self::BLOCK_NEVER_CONTACTS, background: self::defaultBackgroundFor(self::BLOCK_NEVER_CONTACTS)),
                    self::defaultBlock(self::BLOCK_LAST_CONTACTS, background: self::defaultBackgroundFor(self::BLOCK_LAST_CONTACTS)),
                ],
            ],
            [
                'id' => 'activity',
                'blocks' => [
                    self::defaultBlock(self::BLOCK_NOTIFICATIONS, background: self::defaultBackgroundFor(self::BLOCK_NOTIFICATIONS)),
                    self::defaultBlock(self::BLOCK_ORDERS, background: self::defaultBackgroundFor(self::BLOCK_ORDERS)),
                    self::defaultBlock(self::BLOCK_RESERVATIONS, background: self::defaultBackgroundFor(self::BLOCK_RESERVATIONS)),
                    self::defaultBlock(self::BLOCK_STOCK_ALERTS, background: self::defaultBackgroundFor(self::BLOCK_STOCK_ALERTS)),
                    self::defaultBlock(self::BLOCK_REGULAR_PAYMENTS, background: self::defaultBackgroundFor(self::BLOCK_REGULAR_PAYMENTS)),
                    self::defaultBlock(self::BLOCK_MY_LATE_PAYMENTS, background: self::defaultBackgroundFor(self::BLOCK_MY_LATE_PAYMENTS)),
                    self::defaultBlock(self::BLOCK_CUSTOMER_LATE_PAYMENTS, background: self::defaultBackgroundFor(self::BLOCK_CUSTOMER_LATE_PAYMENTS)),
                ],
            ],
        ];
    }

    /**
     * @return array{id: string, collapsed: bool, background: ?string, limit: int}
     */
    public static function defaultBlock(
        string $id,
        bool $collapsed = false,
        ?string $background = null,
        mixed $limit = null,
    ): array {
        return [
            'id' => $id,
            'collapsed' => $collapsed,
            'background' => self::normalizeBackground($background),
            'limit' => self::normalizeLimit($limit, $id),
        ];
    }

    /**
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string, limit: int}>}>
     */
    public static function forUser(User $user): array
    {
        $raw = $user->dashboard_layout;

        if (! self::isCurrentVersion($raw)) {
            return self::defaults();
        }

        return self::normalize($raw);
    }

    public static function isCurrentVersion(mixed $raw): bool
    {
        if (! is_array($raw)) {
            return false;
        }

        return (int) ($raw['version'] ?? 0) >= self::LAYOUT_VERSION;
    }

    /**
     * @param  mixed  $raw
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string, limit: int}>}>
     */
    public static function normalize(mixed $raw): array
    {
        $known = array_flip(self::blockIds());
        $metaById = [];
        $seen = [];
        $columns = [];

        if (is_array($raw)) {
            $rawColumns = $raw['columns'] ?? $raw;
            if (is_array($rawColumns)) {
                foreach ($rawColumns as $index => $column) {
                    if (! is_array($column)) {
                        continue;
                    }

                    $columnId = trim((string) ($column['id'] ?? ''));
                    if ($columnId === '') {
                        $columnId = 'col-'.$index;
                    }

                    $blocks = [];
                    foreach ((array) ($column['blocks'] ?? []) as $block) {
                        if (! is_array($block)) {
                            continue;
                        }

                        $blockId = (string) ($block['id'] ?? '');
                        if ($blockId === '' || ! isset($known[$blockId]) || isset($seen[$blockId])) {
                            continue;
                        }

                        $normalizedBlock = self::defaultBlock(
                            $blockId,
                            (bool) ($block['collapsed'] ?? false),
                            isset($block['background']) ? (string) $block['background'] : null,
                            $block['limit'] ?? null,
                        );
                        $blocks[] = $normalizedBlock;
                        $metaById[$blockId] = $normalizedBlock;
                        $seen[$blockId] = true;
                    }

                    if ($blocks !== []) {
                        $columns[] = [
                            'id' => $columnId,
                            'blocks' => $blocks,
                        ];
                    }
                }
            }
        }

        foreach (self::defaults() as $defaultColumn) {
            $blocks = [];
            foreach ($defaultColumn['blocks'] as $block) {
                if (isset($seen[$block['id']])) {
                    continue;
                }

                $blocks[] = self::defaultBlock(
                    $block['id'],
                    $metaById[$block['id']]['collapsed'] ?? $block['collapsed'],
                    $metaById[$block['id']]['background'] ?? $block['background'],
                    $metaById[$block['id']]['limit'] ?? $block['limit'],
                );
                $seen[$block['id']] = true;
            }

            if ($blocks !== []) {
                $columns[] = [
                    'id' => $defaultColumn['id'],
                    'blocks' => $blocks,
                ];
            }
        }

        return self::capColumns($columns);
    }

    /**
     * Keep at most MAX_COLUMNS; spill leftover blocks into the last kept column.
     *
     * @param  list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string, limit: int}>}>  $columns
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string, limit: int}>}>
     */
    public static function capColumns(array $columns): array
    {
        $columns = array_values($columns);

        if (count($columns) <= self::MAX_COLUMNS) {
            return $columns;
        }

        $kept = array_slice($columns, 0, self::MAX_COLUMNS);
        $last = self::MAX_COLUMNS - 1;

        foreach (array_slice($columns, self::MAX_COLUMNS) as $column) {
            $kept[$last]['blocks'] = array_merge(
                $kept[$last]['blocks'],
                $column['blocks'] ?? [],
            );
        }

        return $kept;
    }

    /**
     * @param  list<array{id?: string, blocks?: list<array{id?: string, collapsed?: bool, background?: ?string, limit?: int}>}>  $columns
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string, limit: int}>}>
     */
    public static function save(User $user, array $columns): array
    {
        $normalized = self::normalize(['columns' => $columns]);
        $user->forceFill([
            'dashboard_layout' => [
                'version' => self::LAYOUT_VERSION,
                'columns' => $normalized,
            ],
        ])->save();

        return $normalized;
    }

    public static function reset(User $user): array
    {
        $defaults = self::defaults();
        $user->forceFill([
            'dashboard_layout' => [
                'version' => self::LAYOUT_VERSION,
                'columns' => $defaults,
            ],
        ])->save();

        return $defaults;
    }

    /**
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string, limit: int}>}>
     */
    public static function toggleCollapsed(User $user, string $blockId, ?bool $collapsed = null): array
    {
        $layout = self::forUser($user);
        $found = false;

        foreach ($layout as &$column) {
            foreach ($column['blocks'] as &$block) {
                if ($block['id'] !== $blockId) {
                    continue;
                }

                $block['collapsed'] = $collapsed ?? ! $block['collapsed'];
                $found = true;
                break 2;
            }
        }
        unset($column, $block);

        if (! $found) {
            return $layout;
        }

        return self::save($user, $layout);
    }

    /**
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string, limit: int}>}>
     */
    public static function setBackground(User $user, string $blockId, ?string $background): array
    {
        $layout = self::forUser($user);
        $found = false;
        $normalized = self::normalizeBackground($background);

        foreach ($layout as &$column) {
            foreach ($column['blocks'] as &$block) {
                if ($block['id'] !== $blockId) {
                    continue;
                }

                $block['background'] = $normalized;
                $found = true;
                break 2;
            }
        }
        unset($column, $block);

        if (! $found) {
            return $layout;
        }

        return self::save($user, $layout);
    }

    /**
     * Flat map of block id => collapsed for quick blade checks.
     *
     * @return array<string, bool>
     */
    public static function collapsedMap(User $user): array
    {
        $map = [];
        foreach (self::forUser($user) as $column) {
            foreach ($column['blocks'] as $block) {
                $map[$block['id']] = $block['collapsed'];
            }
        }

        return $map;
    }

    /**
     * Flat map of block id => background hex (or null for default white).
     *
     * @return array<string, ?string>
     */
    public static function backgroundMap(User $user): array
    {
        $map = [];
        foreach (self::forUser($user) as $column) {
            foreach ($column['blocks'] as $block) {
                $map[$block['id']] = $block['background'];
            }
        }

        return $map;
    }

    /**
     * Flat map of block id => row limit.
     *
     * @return array<string, int>
     */
    public static function limitMap(User $user): array
    {
        $map = [];
        foreach (self::forUser($user) as $column) {
            foreach ($column['blocks'] as $block) {
                $map[$block['id']] = self::normalizeLimit($block['limit'] ?? null, $block['id']);
            }
        }

        return $map;
    }

    public static function normalizeBackground(mixed $color): ?string
    {
        if (! is_string($color)) {
            return null;
        }

        $color = strtoupper(trim($color));
        if ($color === '') {
            return null;
        }

        if (preg_match('/^#([A-F0-9]{3})$/', $color, $m) === 1) {
            $hex = $m[1];
            $color = '#'.$hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        if (preg_match('/^#([A-F0-9]{6})$/', $color) !== 1) {
            return null;
        }

        if ($color === self::DEFAULT_BACKGROUND) {
            return null;
        }

        return $color;
    }
}
