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

    public const DEFAULT_BACKGROUND = '#FFFFFF';

    /**
     * Soft presets shown next to the free color picker.
     *
     * @return list<string>
     */
    public static function backgroundPresets(): array
    {
        return [
            '#FFFFFF',
            '#F7F4EF',
            '#F3F6F2',
            '#EEF3F8',
            '#F8F0F2',
            '#F8F5E9',
            '#F2F2F2',
        ];
    }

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
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string}>}>
     */
    public static function defaults(): array
    {
        return [
            [
                'id' => 'ops',
                'blocks' => [
                    self::defaultBlock(self::BLOCK_MISSING_APPROVALS),
                    self::defaultBlock(self::BLOCK_TASKS),
                    self::defaultBlock(self::BLOCK_NOTES),
                ],
            ],
            [
                'id' => 'pipeline',
                'blocks' => [
                    self::defaultBlock(self::BLOCK_CARGOS),
                    self::defaultBlock(self::BLOCK_CONTACTS),
                    self::defaultBlock(self::BLOCK_LAST_CONTACTS),
                    self::defaultBlock(self::BLOCK_NEVER_CONTACTS),
                ],
            ],
            [
                'id' => 'activity',
                'blocks' => [
                    self::defaultBlock(self::BLOCK_ORDERS),
                    self::defaultBlock(self::BLOCK_NOTIFICATIONS),
                    self::defaultBlock(self::BLOCK_MY_LATE_PAYMENTS),
                    self::defaultBlock(self::BLOCK_CUSTOMER_LATE_PAYMENTS),
                    self::defaultBlock(self::BLOCK_STOCK_ALERTS),
                ],
            ],
        ];
    }

    /**
     * @return array{id: string, collapsed: bool, background: ?string}
     */
    public static function defaultBlock(string $id, bool $collapsed = false, ?string $background = null): array
    {
        return [
            'id' => $id,
            'collapsed' => $collapsed,
            'background' => self::normalizeBackground($background),
        ];
    }

    /**
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string}>}>
     */
    public static function forUser(User $user): array
    {
        return self::normalize($user->dashboard_layout);
    }

    /**
     * @param  mixed  $raw
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string}>}>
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
                    $metaById[$block['id']]['background'] ?? null,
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
     * @param  list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string}>}>  $columns
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string}>}>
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
     * @param  list<array{id?: string, blocks?: list<array{id?: string, collapsed?: bool, background?: ?string}>}>  $columns
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string}>}>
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
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string}>}>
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
     * @return list<array{id: string, blocks: list<array{id: string, collapsed: bool, background: ?string}>}>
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
