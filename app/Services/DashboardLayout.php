<?php

namespace App\Services;

use App\Models\User;

class DashboardLayout
{
    public const MAX_COLUMNS = 3;

    public const BLOCK_MISSING_APPROVALS = 'missing_approvals';

    public const BLOCK_TASKS = 'tasks';

    public const BLOCK_NOTES = 'notes';

    public const BLOCK_CARGOS = 'cargos';

    public const BLOCK_CONTACTS = 'contacts';

    public const BLOCK_LAST_CONTACTS = 'last_contacts';

    public const BLOCK_NEVER_CONTACTS = 'never_contacts';

    public const BLOCK_ORDERS = 'orders';

    public const BLOCK_NOTIFICATIONS = 'notifications';

    public const BLOCK_MY_LATE_PAYMENTS = 'my_late_payments';

    public const BLOCK_CUSTOMER_LATE_PAYMENTS = 'customer_late_payments';

    public const BLOCK_STOCK_ALERTS = 'stock_alerts';

    /**
     * @return list<string>
     */
    public static function blockIds(): array
    {
        return [
            self::BLOCK_MISSING_APPROVALS,
            self::BLOCK_TASKS,
            self::BLOCK_NOTES,
            self::BLOCK_CARGOS,
            self::BLOCK_CONTACTS,
            self::BLOCK_LAST_CONTACTS,
            self::BLOCK_NEVER_CONTACTS,
            self::BLOCK_ORDERS,
            self::BLOCK_NOTIFICATIONS,
            self::BLOCK_MY_LATE_PAYMENTS,
            self::BLOCK_CUSTOMER_LATE_PAYMENTS,
            self::BLOCK_STOCK_ALERTS,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function blockLabels(): array
    {
        return [
            self::BLOCK_MISSING_APPROVALS => 'Missing approvals',
            self::BLOCK_TASKS => 'Tasks',
            self::BLOCK_NOTES => 'Notes',
            self::BLOCK_CARGOS => 'Incoming cargos',
            self::BLOCK_CONTACTS => 'Upcoming contact',
            self::BLOCK_LAST_CONTACTS => 'Last contacts',
            self::BLOCK_NEVER_CONTACTS => 'New and never contacted',
            self::BLOCK_ORDERS => 'Orders',
            self::BLOCK_NOTIFICATIONS => 'Notifications',
            self::BLOCK_MY_LATE_PAYMENTS => 'My late payments',
            self::BLOCK_CUSTOMER_LATE_PAYMENTS => 'Customer late payments',
            self::BLOCK_STOCK_ALERTS => 'Stock alerts',
        ];
    }

    /**
     * Default 3-column layout (fits MacBook / ~1280–1440px content widths).
     *
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool}>}>
     */
    public static function defaults(): array
    {
        return [
            [
                'id' => 'ops',
                'blocks' => [
                    ['id' => self::BLOCK_MISSING_APPROVALS, 'collapsed' => false],
                    ['id' => self::BLOCK_TASKS, 'collapsed' => false],
                    ['id' => self::BLOCK_NOTES, 'collapsed' => false],
                ],
            ],
            [
                'id' => 'pipeline',
                'blocks' => [
                    ['id' => self::BLOCK_CARGOS, 'collapsed' => false],
                    ['id' => self::BLOCK_CONTACTS, 'collapsed' => false],
                    ['id' => self::BLOCK_LAST_CONTACTS, 'collapsed' => false],
                    ['id' => self::BLOCK_NEVER_CONTACTS, 'collapsed' => false],
                ],
            ],
            [
                'id' => 'activity',
                'blocks' => [
                    ['id' => self::BLOCK_ORDERS, 'collapsed' => false],
                    ['id' => self::BLOCK_NOTIFICATIONS, 'collapsed' => false],
                    ['id' => self::BLOCK_MY_LATE_PAYMENTS, 'collapsed' => false],
                    ['id' => self::BLOCK_CUSTOMER_LATE_PAYMENTS, 'collapsed' => false],
                    ['id' => self::BLOCK_STOCK_ALERTS, 'collapsed' => false],
                ],
            ],
        ];
    }

    /**
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool}>}>
     */
    public static function forUser(User $user): array
    {
        return self::normalize($user->dashboard_layout);
    }

    /**
     * @param  mixed  $raw
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool}>}>
     */
    public static function normalize(mixed $raw): array
    {
        $known = array_flip(self::blockIds());
        $collapsedById = [];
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

                        $collapsed = (bool) ($block['collapsed'] ?? false);
                        $blocks[] = [
                            'id' => $blockId,
                            'collapsed' => $collapsed,
                        ];
                        $collapsedById[$blockId] = $collapsed;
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

                $blocks[] = [
                    'id' => $block['id'],
                    'collapsed' => $collapsedById[$block['id']] ?? $block['collapsed'],
                ];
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
     * @param  list<array{id: string, blocks: list<array{id: string, collapsed: bool}>}>  $columns
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool}>}>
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
     * @param  list<array{id?: string, blocks?: list<array{id?: string, collapsed?: bool}>}>  $columns
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool}>}>
     */
    public static function save(User $user, array $columns): array
    {
        $normalized = self::normalize(['columns' => $columns]);
        $user->forceFill([
            'dashboard_layout' => ['columns' => $normalized],
        ])->save();

        return $normalized;
    }

    public static function reset(User $user): array
    {
        $defaults = self::defaults();
        $user->forceFill([
            'dashboard_layout' => null,
        ])->save();

        return $defaults;
    }

    /**
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool}>}>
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
}
