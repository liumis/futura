<?php

namespace App\Services;

use App\Enums\AdminModule;
use App\Filament\Admin\Pages\CustomizeMenu;
use App\Filament\Admin\Pages\MonthlyPayment;
use App\Filament\Admin\Pages\IssueInvoice;
use App\Filament\Admin\Pages\NewInvoice;
use App\Filament\Admin\Pages\ViewAllMenu;
use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Resources\Tasks\TaskResource;
use App\Models\NavigationGroup as NavigationGroupModel;
use App\Models\NavigationItem as NavigationItemModel;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

final class AdminNavigation
{
    public const VIEW_ALL_KEY = 'meta:view-all';

    public const CTA_NEW_ORDER = 'cta:new-order';

    public const CTA_AUTO_ORDER = 'cta:auto-order';

    public const CTA_NEW_TASK = 'cta:new-task';

    public const CTA_NEW_INVOICE = 'cta:new-invoice';

    public const CTA_ISSUE_INVOICE = 'cta:issue-invoice';

    public const CTA_NEW_DOCUMENT = 'cta:new-document';

    public const CTA_PAYMENTS = 'cta:payments';

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     group: ?string,
     *     icon: mixed,
     *     sort: int,
     *     url: string|\Closure(): string,
     *     active_when: ?\Closure,
     *     module: AdminModule,
     *     extra_attributes: array<string, mixed>
     * }>
     */
    public static function ctaDefinitions(): array
    {
        return [
            [
                'key' => self::CTA_NEW_ORDER,
                'label' => 'New order',
                'group' => 'Products and orders',
                'icon' => 'heroicon-o-plus-circle',
                'sort' => 99,
                'url' => fn (): string => OrderResource::getUrl('create'),
                'active_when' => fn (): bool => request()->routeIs(OrderResource::getRouteBaseName().'.create'),
                'module' => AdminModule::Orders,
                'extra_attributes' => ['class' => 'fi-sidebar-new-order'],
            ],
            [
                'key' => self::CTA_AUTO_ORDER,
                'label' => 'Auto order',
                'group' => 'Stock',
                'icon' => 'heroicon-o-sparkles',
                'sort' => 0,
                'url' => fn (): string => CargoResource::getUrl('create').'?'.http_build_query(['auto_order' => 1]),
                'active_when' => fn (): bool => request()->routeIs(CargoResource::getRouteBaseName().'.create')
                    && request()->boolean('auto_order'),
                'module' => AdminModule::WarehouseShipping,
                'extra_attributes' => ['class' => 'fi-sidebar-new-order'],
            ],
            [
                'key' => self::CTA_NEW_TASK,
                'label' => 'TASK',
                'group' => 'Tasks',
                'icon' => 'heroicon-o-plus-circle',
                'sort' => 99,
                'url' => fn (): string => TaskResource::getUrl('create'),
                'active_when' => fn (): bool => request()->routeIs(TaskResource::getRouteBaseName().'.create'),
                'module' => AdminModule::Tasks,
                'extra_attributes' => ['class' => 'fi-sidebar-new-order'],
            ],
            [
                'key' => self::CTA_ISSUE_INVOICE,
                'label' => 'Issue invoice',
                'group' => 'Finances',
                'icon' => 'heroicon-o-document-plus',
                'sort' => 98,
                'url' => fn (): string => IssueInvoice::getUrl(),
                'active_when' => fn (): bool => request()->routeIs(IssueInvoice::getRouteName()),
                'module' => AdminModule::Finances,
                'extra_attributes' => ['class' => 'fi-sidebar-new-order'],
            ],
            [
                'key' => self::CTA_NEW_INVOICE,
                'label' => 'Upload invoice',
                'group' => 'Finances',
                'icon' => 'heroicon-o-arrow-up-tray',
                'sort' => 99,
                'url' => fn (): string => NewInvoice::getUrl(),
                'active_when' => fn (): bool => request()->routeIs(NewInvoice::getRouteName()),
                'module' => AdminModule::Finances,
                'extra_attributes' => ['class' => 'fi-sidebar-new-order'],
            ],
            [
                'key' => self::CTA_NEW_DOCUMENT,
                'label' => 'New document',
                'group' => 'Documents',
                'icon' => 'heroicon-o-plus-circle',
                'sort' => 99,
                'url' => fn (): string => DocumentResource::getUrl('create'),
                'active_when' => fn (): bool => request()->routeIs(DocumentResource::getRouteBaseName().'.create'),
                'module' => AdminModule::Documents,
                'extra_attributes' => ['class' => 'fi-sidebar-new-order'],
            ],
            [
                'key' => self::CTA_PAYMENTS,
                'label' => 'Payments',
                'group' => 'Employees & contracts',
                'icon' => 'heroicon-o-plus-circle',
                'sort' => 99,
                'url' => fn (): string => MonthlyPayment::getUrl(),
                'active_when' => fn (): bool => request()->routeIs(MonthlyPayment::getRouteName())
                    || request()->routeIs(\App\Filament\Admin\Pages\PaymentReports::getRouteName()),
                'module' => AdminModule::EmployeesContracts,
                'extra_attributes' => ['class' => 'fi-sidebar-new-order'],
            ],
        ];
    }

    /**
     * @return list<NavigationItem>
     */
    public static function panelCtaNavigationItems(): array
    {
        $items = [];

        foreach (self::ctaDefinitions() as $cta) {
            $module = $cta['module'];

            $item = NavigationItem::make($cta['label'])
                ->label($cta['label'])
                ->icon($cta['icon'])
                ->url($cta['url'])
                ->group($cta['group'])
                ->sort($cta['sort'])
                ->visible(fn (): bool => auth()->user()?->canAccessModule($module) ?? false)
                ->isActiveWhen($cta['active_when'])
                ->extraAttributes($cta['extra_attributes']);

            $items[] = $item;
        }

        return $items;
    }

    public static function keyForClass(string $class): string
    {
        if (is_subclass_of($class, Resource::class)) {
            return 'resource:'.$class;
        }

        return 'page:'.$class;
    }

    public static function hasCustomization(?User $user = null): bool
    {
        return NavigationItemModel::query()->exists();
    }

    /**
     * Catalog of ACL-allowed navigable entries for the current panel user.
     *
     * @return array<string, array{
     *     key: string,
     *     label: string,
     *     group: ?string,
     *     icon: mixed,
     *     sort: int,
     *     url: ?string,
     *     factory: \Closure(): NavigationItem,
     *     extra_attributes: array<string, mixed>
     * }>
     */
    public static function catalogFor(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $panel = self::adminPanel();
        $catalog = [];

        foreach ($panel->getPages() as $page) {
            if (in_array($page, [CustomizeMenu::class, ViewAllMenu::class], true)) {
                continue;
            }

            if (! $page::shouldRegisterNavigation()) {
                continue;
            }

            if (! $page::canAccess()) {
                continue;
            }

            $items = $page::getNavigationItems();
            $item = $items[0] ?? null;

            if (! $item instanceof NavigationItem || ! $item->isVisible()) {
                continue;
            }

            $key = self::keyForClass($page);
            $catalog[$key] = self::snapshotFromNavigationItem(
                $key,
                $item,
                fn (): NavigationItem => $page::getNavigationItems()[0],
            );
        }

        foreach ($panel->getResources() as $resource) {
            if (! $resource::shouldRegisterNavigation()) {
                continue;
            }

            if (! $resource::canAccess()) {
                continue;
            }

            $items = $resource::getNavigationItems();
            $item = $items[0] ?? null;

            if (! $item instanceof NavigationItem || ! $item->isVisible()) {
                continue;
            }

            $key = self::keyForClass($resource);
            $catalog[$key] = self::snapshotFromNavigationItem(
                $key,
                $item,
                fn (): NavigationItem => $resource::getNavigationItems()[0],
            );
        }

        foreach (self::ctaDefinitions() as $cta) {
            if (! $user->canAccessModule($cta['module'])) {
                continue;
            }

            $url = $cta['url'];
            $resolvedUrl = is_callable($url) ? $url() : $url;

            $catalog[$cta['key']] = [
                'key' => $cta['key'],
                'label' => $cta['label'],
                'group' => $cta['group'],
                'icon' => $cta['icon'],
                'sort' => $cta['sort'],
                'url' => $resolvedUrl,
                'factory' => function () use ($cta): NavigationItem {
                    return NavigationItem::make($cta['label'])
                        ->label($cta['label'])
                        ->icon($cta['icon'])
                        ->url($cta['url'])
                        ->sort($cta['sort'])
                        ->isActiveWhen($cta['active_when'])
                        ->extraAttributes($cta['extra_attributes']);
                },
                'extra_attributes' => $cta['extra_attributes'],
            ];
        }

        return $catalog;
    }

    public static function build(NavigationBuilder $builder): NavigationBuilder
    {
        /** @var User|null $user */
        $user = auth()->user();
        $catalog = self::catalogFor($user);

        if ($user === null || $catalog === []) {
            return $builder;
        }

        if (! self::hasCustomization()) {
            return self::buildDefault($builder, $catalog);
        }

        return self::buildCustom($builder, $catalog);
    }

    /**
     * @param  array<string, array<string, mixed>>  $catalog
     */
    private static function buildDefault(NavigationBuilder $builder, array $catalog): NavigationBuilder
    {
        $grouped = collect($catalog)
            ->sortBy(fn (array $entry): array => [
                (string) ($entry['group'] ?? ''),
                (int) ($entry['sort'] ?? 0),
                (string) ($entry['label'] ?? ''),
            ])
            ->groupBy(fn (array $entry): string => (string) ($entry['group'] ?? ''));

        $registeredOrder = array_values(array_filter(array_map(
            fn (NavigationGroup|string $group): ?string => $group instanceof NavigationGroup
                ? $group->getLabel()
                : $group,
            self::adminPanel()->getNavigationGroups(),
        )));

        $orderedGroupNames = collect($grouped->keys())
            ->sortBy(function (string $name) use ($registeredOrder): int {
                if ($name === '') {
                    return -1;
                }

                $index = array_search($name, $registeredOrder, true);

                return $index === false ? count($registeredOrder) + 1 : $index;
            })
            ->values();

        foreach ($orderedGroupNames as $groupName) {
            /** @var Collection<int, array<string, mixed>> $entries */
            $entries = $grouped->get($groupName, collect());
            $items = self::nestItemsByParent(
                $entries
                    ->map(fn (array $entry): NavigationItem => self::makeItem($entry))
                    ->values()
                    ->all()
            );

            if ($groupName === '') {
                $builder->items($items);

                continue;
            }

            $builder->group(
                NavigationGroup::make($groupName)
                    ->collapsed()
                    ->items($items),
            );
        }

        return $builder;
    }

    /**
     * @param  array<string, array<string, mixed>>  $catalog
     */
    private static function buildCustom(NavigationBuilder $builder, array $catalog): NavigationBuilder
    {
        $groups = NavigationGroupModel::query()
            ->orderBy('sort')
            ->get()
            ->keyBy('id');

        $prefs = NavigationItemModel::query()
            ->orderBy('sort')
            ->get()
            ->keyBy('item_key');

        $primaryKeys = [];
        $overflow = [];

        /** @var array<string, list<NavigationItem>> $bucketed */
        $bucketed = [
            '__ungrouped' => [],
        ];

        foreach ($groups as $group) {
            $bucketed['g:'.$group->getKey()] = [];
        }

        $sort = 0;

        foreach ($prefs as $pref) {
            $entry = $catalog[$pref->item_key] ?? null;

            if ($entry === null) {
                continue;
            }

            if (! $pref->visible) {
                $overflow[$pref->item_key] = $entry;

                continue;
            }

            $primaryKeys[] = $pref->item_key;
            $item = self::makeItem($entry, $pref->custom_label, $sort++);

            if ($pref->group_id !== null && isset($bucketed['g:'.$pref->group_id])) {
                $bucketed['g:'.$pref->group_id][] = $item;
            } else {
                $bucketed['__ungrouped'][] = $item;
            }
        }

        // New catalog items not yet saved in Customize Menu prefs: append into the
        // matching default group (e.g. Finances → SAM report) so they are findable.
        // Only fall back to View all when no matching named group exists.
        foreach ($catalog as $key => $entry) {
            if (isset($prefs[$key]) || in_array($key, $primaryKeys, true)) {
                continue;
            }

            $defaultGroupName = $entry['group'] ?? null;
            $matchedGroup = is_string($defaultGroupName) && $defaultGroupName !== ''
                ? $groups->first(fn (NavigationGroupModel $group): bool => $group->name === $defaultGroupName)
                : null;

            if ($matchedGroup === null && is_string($defaultGroupName) && $defaultGroupName !== '') {
                foreach ($prefs as $siblingPref) {
                    $sibling = $catalog[$siblingPref->item_key] ?? null;
                    if (($sibling['group'] ?? null) !== $defaultGroupName || $siblingPref->group_id === null) {
                        continue;
                    }

                    $matchedGroup = $groups->get($siblingPref->group_id);
                    if ($matchedGroup !== null) {
                        break;
                    }
                }
            }

            if ($matchedGroup !== null) {
                $bucketed['g:'.$matchedGroup->getKey()][] = self::makeItem($entry, null, $sort++);
                $primaryKeys[] = $key;

                continue;
            }

            if ($defaultGroupName === null || $defaultGroupName === '') {
                $bucketed['__ungrouped'][] = self::makeItem($entry, null, $sort++);
                $primaryKeys[] = $key;

                continue;
            }

            $overflow[$key] = $entry;
        }

        if ($bucketed['__ungrouped'] !== []) {
            $builder->items(self::nestItemsByParent($bucketed['__ungrouped']));
        }

        foreach ($groups as $group) {
            $items = self::nestItemsByParent($bucketed['g:'.$group->getKey()] ?? []);

            if ($items === []) {
                continue;
            }

            $navGroup = NavigationGroup::make($group->name)
                ->collapsed()
                ->items($items);

            if (filled($group->color)) {
                $navGroup->extraSidebarAttributes(self::groupColorAttributes((string) $group->color));
            }

            $builder->group($navGroup);
        }

        if ($overflow !== []) {
            $builder->item(
                NavigationItem::make('View all')
                    ->label('View all')
                    ->icon('heroicon-o-ellipsis-horizontal-circle')
                    ->url(fn (): string => ViewAllMenu::getUrl())
                    ->sort(10_000)
                    ->isActiveWhen(fn (): bool => request()->routeIs(ViewAllMenu::getRouteName())),
            );
        }

        return $builder;
    }

    /**
     * Nest Filament parentItem children under matching labels (group → parent → page).
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    public static function nestItemsByParent(array $items): array
    {
        $collection = collect($items)
            ->filter(fn (mixed $item): bool => $item instanceof NavigationItem && $item->isVisible())
            ->sortBy(fn (NavigationItem $item): int => $item->getSort())
            ->values();

        $parents = $collection
            ->filter(fn (NavigationItem $item): bool => blank($item->getParentItem()))
            ->keyBy(fn (NavigationItem $item): string => $item->getLabel());

        $orphans = [];

        $collection
            ->filter(fn (NavigationItem $item): bool => filled($item->getParentItem()))
            ->groupBy(fn (NavigationItem $item): string => (string) $item->getParentItem())
            ->each(function (Collection $children, string $parentLabel) use ($parents, &$orphans): void {
                if (! $parents->has($parentLabel)) {
                    foreach ($children as $child) {
                        $orphans[] = $child;
                    }

                    return;
                }

                $sortedChildren = $children
                    ->sortBy(fn (NavigationItem $item): int => $item->getSort())
                    ->values()
                    ->all();

                $parents->get($parentLabel)->childItems($sortedChildren);
            });

        return $parents
            ->values()
            ->merge($orphans)
            ->filter(fn (NavigationItem $item): bool => filled($item->getChildItems()) || filled($item->getUrl()))
            ->values()
            ->all();
    }

    /**
     * @param  array{
     *     key?: string,
     *     label: string,
     *     group?: ?string,
     *     icon?: mixed,
     *     sort?: int,
     *     url?: ?string,
     *     factory?: \Closure(): NavigationItem,
     *     extra_attributes?: array<string, mixed>
     * }  $entry
     */
    public static function makeItem(array $entry, ?string $customLabel = null, ?int $sortOverride = null): NavigationItem
    {
        $label = filled($customLabel) ? $customLabel : (string) $entry['label'];

        if (($entry['factory'] ?? null) instanceof \Closure) {
            $item = ($entry['factory'])();
            $item->label($label);
            $item->sort($sortOverride ?? (int) ($entry['sort'] ?? 0));

            return $item;
        }

        $item = NavigationItem::make($label)
            ->label($label)
            ->icon($entry['icon'] ?? null)
            ->url($entry['url'] ?? null)
            ->sort($sortOverride ?? (int) ($entry['sort'] ?? 0));

        if (! empty($entry['extra_attributes'])) {
            $item->extraAttributes($entry['extra_attributes']);
        }

        return $item;
    }

    /**
     * @return array<string, string>
     */
    public static function groupColorAttributes(string $color): array
    {
        $color = trim($color);

        if ($color === '') {
            return [];
        }

        if (str_starts_with($color, '#')) {
            return [
                'data-nav-color' => $color,
                'style' => '--nav-group-color: '.$color,
                'class' => 'fi-sidebar-group--colored',
            ];
        }

        return [
            'data-nav-color' => $color,
            'class' => 'fi-sidebar-group--colored fi-sidebar-group--color-'.$color,
        ];
    }

    public static function urlForItemKey(User $user, string $itemKey): ?string
    {
        $catalog = self::catalogFor($user);
        $entry = $catalog[$itemKey] ?? null;

        if ($entry === null) {
            return null;
        }

        $url = $entry['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    public static function landingItemKey(User $user): ?string
    {
        $key = NavigationItemModel::query()
            ->where('is_landing', true)
            ->value('item_key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Persist global customize-menu editor state (shared by all users).
     *
     * @param  list<array{id?: int|string|null, name: string, color?: ?string, sort: int}>  $groups
     * @param  list<array{
     *     item_key: string,
     *     visible: bool,
     *     sort: int,
     *     custom_label?: ?string,
     *     group_temp_id?: int|string|null,
     *     is_landing?: bool
     * }>  $items
     */
    public static function saveCustomization(User $user, array $groups, array $items): void
    {
        $catalog = self::catalogFor($user);
        $allowedKeys = array_keys($catalog);

        DB::transaction(function () use ($groups, $items, $allowedKeys): void {
            NavigationItemModel::query()->delete();
            NavigationGroupModel::query()->delete();

            $tempToId = [];

            foreach (collect($groups)->sortBy('sort')->values() as $index => $group) {
                $name = trim((string) ($group['name'] ?? ''));

                if ($name === '') {
                    continue;
                }

                $created = NavigationGroupModel::query()->create([
                    'name' => $name,
                    'color' => self::normalizeColor($group['color'] ?? null),
                    'sort' => (int) ($group['sort'] ?? $index),
                ]);

                $tempId = $group['id'] ?? $group['temp_id'] ?? null;

                if ($tempId !== null && $tempId !== '') {
                    $tempToId[(string) $tempId] = $created->getKey();
                }
            }

            $landingAssigned = false;

            foreach (collect($items)->sortBy('sort')->values() as $index => $item) {
                $key = (string) ($item['item_key'] ?? '');

                if ($key === '' || ! in_array($key, $allowedKeys, true)) {
                    continue;
                }

                $groupTemp = $item['group_temp_id'] ?? $item['group_id'] ?? null;
                $groupId = null;

                if ($groupTemp !== null && $groupTemp !== '' && $groupTemp !== '__ungrouped') {
                    $groupId = $tempToId[(string) $groupTemp] ?? null;
                }

                $isLanding = (! $landingAssigned) && (bool) ($item['is_landing'] ?? false);

                if ($isLanding) {
                    $landingAssigned = true;
                }

                $customLabel = isset($item['custom_label']) ? trim((string) $item['custom_label']) : null;

                NavigationItemModel::query()->create([
                    'item_key' => $key,
                    'visible' => (bool) ($item['visible'] ?? true),
                    'sort' => (int) ($item['sort'] ?? $index),
                    'custom_label' => $customLabel !== '' ? $customLabel : null,
                    'group_id' => $groupId,
                    'is_landing' => $isLanding,
                ]);
            }
        });
    }

    public static function resetCustomization(User $user): void
    {
        DB::transaction(function (): void {
            NavigationItemModel::query()->delete();
            NavigationGroupModel::query()->delete();
        });
    }

    /**
     * Editor payload for Customize menu page.
     *
     * @return array{
     *     groups: list<array{id: string, name: string, color: ?string, sort: int}>,
     *     items: list<array{
     *         item_key: string,
     *         label: string,
     *         default_label: string,
     *         custom_label: ?string,
     *         visible: bool,
     *         sort: int,
     *         group_temp_id: ?string,
     *         is_landing: bool,
     *         default_group: ?string,
     *         icon: mixed
     *     }>
     * }
     */
    public static function editorStateFor(User $user): array
    {
        $catalog = self::catalogFor($user);

        $groups = NavigationGroupModel::query()
            ->orderBy('sort')
            ->get();

        $prefs = NavigationItemModel::query()
            ->orderBy('sort')
            ->get()
            ->keyBy('item_key');

        if ($groups->isEmpty() && $prefs->isEmpty()) {
            $defaultGroups = collect($catalog)
                ->pluck('group')
                ->filter()
                ->unique()
                ->values();

            $groupPayload = [];
            $groupNameToTemp = [];

            foreach ($defaultGroups as $index => $name) {
                $tempId = 'default-'.$index;
                $groupNameToTemp[$name] = $tempId;
                $groupPayload[] = [
                    'id' => $tempId,
                    'name' => (string) $name,
                    'color' => null,
                    'sort' => $index,
                ];
            }

            $itemPayload = [];
            $sort = 0;

            foreach (collect($catalog)->sortBy(fn (array $e): array => [
                (string) ($e['group'] ?? ''),
                (int) ($e['sort'] ?? 0),
                (string) $e['label'],
            ]) as $entry) {
                $defaultGroup = $entry['group'] ?? null;
                $itemPayload[] = [
                    'item_key' => $entry['key'],
                    'label' => $entry['label'],
                    'default_label' => $entry['label'],
                    'custom_label' => null,
                    'visible' => true,
                    'sort' => $sort++,
                    'group_temp_id' => $defaultGroup !== null
                        ? ($groupNameToTemp[$defaultGroup] ?? null)
                        : null,
                    'is_landing' => false,
                    'default_group' => $defaultGroup,
                    'icon' => $entry['icon'] ?? null,
                ];
            }

            return [
                'groups' => $groupPayload,
                'items' => $itemPayload,
            ];
        }

        $groupPayload = $groups->values()->map(function (NavigationGroupModel $group, int $index): array {
            return [
                'id' => (string) $group->getKey(),
                'name' => $group->name,
                'color' => $group->color,
                'sort' => $group->sort ?? $index,
            ];
        })->all();

        $itemPayload = [];
        $sort = 0;
        $seen = [];

        foreach ($prefs as $pref) {
            $entry = $catalog[$pref->item_key] ?? null;

            if ($entry === null) {
                continue;
            }

            $seen[$pref->item_key] = true;
            $itemPayload[] = [
                'item_key' => $pref->item_key,
                'label' => $entry['label'],
                'default_label' => $entry['label'],
                'custom_label' => $pref->custom_label,
                'visible' => (bool) $pref->visible,
                'sort' => $pref->sort ?? $sort,
                'group_temp_id' => $pref->group_id !== null ? (string) $pref->group_id : null,
                'is_landing' => (bool) $pref->is_landing,
                'default_group' => $entry['group'] ?? null,
                'icon' => $entry['icon'] ?? null,
            ];
            $sort++;
        }

        $groupNameToId = $groups->mapWithKeys(
            fn (NavigationGroupModel $group): array => [(string) $group->name => (string) $group->getKey()],
        );

        foreach ($catalog as $key => $entry) {
            if (isset($seen[$key])) {
                continue;
            }

            $defaultGroup = $entry['group'] ?? null;
            $matchedGroupId = is_string($defaultGroup) && $defaultGroup !== ''
                ? ($groupNameToId[$defaultGroup] ?? null)
                : null;

            $itemPayload[] = [
                'item_key' => $key,
                'label' => $entry['label'],
                'default_label' => $entry['label'],
                'custom_label' => null,
                'visible' => true,
                'sort' => $sort++,
                'group_temp_id' => $matchedGroupId,
                'is_landing' => false,
                'default_group' => $defaultGroup,
                'icon' => $entry['icon'] ?? null,
            ];
        }

        return [
            'groups' => $groupPayload,
            'items' => $itemPayload,
        ];
    }

    /**
     * @return list<array{key: string, label: string, group: ?string, url: ?string, icon: mixed}>
     */
    public static function overflowItemsFor(User $user): array
    {
        $catalog = self::catalogFor($user);

        if (! self::hasCustomization()) {
            return [];
        }

        $prefs = NavigationItemModel::query()
            ->get()
            ->keyBy('item_key');

        $overflow = [];

        $groups = NavigationGroupModel::query()->get();

        foreach ($catalog as $key => $entry) {
            $pref = $prefs->get($key);

            // Explicitly hidden items stay in View all.
            if ($pref !== null && ! $pref->visible) {
                $overflow[] = [
                    'key' => $key,
                    'label' => filled($pref->custom_label) ? (string) $pref->custom_label : (string) $entry['label'],
                    'group' => $entry['group'] ?? null,
                    'url' => $entry['url'] ?? null,
                    'icon' => $entry['icon'] ?? null,
                ];

                continue;
            }

            if ($pref !== null) {
                continue;
            }

            // Missing prefs are auto-pinned into the default group in the sidebar;
            // only list them in View all when that group no longer exists.
            $defaultGroupName = $entry['group'] ?? null;
            $hasMatchingGroup = is_string($defaultGroupName) && $defaultGroupName !== ''
                && $groups->contains(fn (NavigationGroupModel $group): bool => $group->name === $defaultGroupName);

            if ($hasMatchingGroup || $defaultGroupName === null || $defaultGroupName === '') {
                continue;
            }

            $overflow[] = [
                'key' => $key,
                'label' => (string) $entry['label'],
                'group' => $defaultGroupName,
                'url' => $entry['url'] ?? null,
                'icon' => $entry['icon'] ?? null,
            ];
        }

        usort($overflow, fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $overflow;
    }

    private static function adminPanel(): Panel
    {
        return Filament::getPanel('admin');
    }

    /**
     * @param  \Closure(): NavigationItem  $factory
     * @return array{
     *     key: string,
     *     label: string,
     *     group: ?string,
     *     icon: mixed,
     *     sort: int,
     *     url: ?string,
     *     factory: \Closure(): NavigationItem,
     *     extra_attributes: array<string, mixed>
     * }
     */
    private static function snapshotFromNavigationItem(string $key, NavigationItem $item, \Closure $factory): array
    {
        $group = $item->getGroup();

        if ($group instanceof \UnitEnum) {
            $group = $group instanceof \BackedEnum ? (string) $group->value : $group->name;
        }

        $url = null;

        try {
            $url = $item->getUrl();
        } catch (Throwable) {
            $url = null;
        }

        return [
            'key' => $key,
            'label' => $item->getLabel(),
            'group' => is_string($group) ? $group : null,
            'icon' => $item->getIcon(),
            'sort' => (int) $item->getSort(),
            'url' => $url,
            'factory' => $factory,
            'extra_attributes' => $item->getExtraAttributes(),
        ];
    }

    private static function normalizeColor(mixed $color): ?string
    {
        if (! is_string($color)) {
            return null;
        }

        $color = trim($color);

        if ($color === '') {
            return null;
        }

        if (preg_match('/^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$/', $color) === 1) {
            return strtoupper($color);
        }

        $allowed = ['primary', 'danger', 'warning', 'success', 'info', 'gray'];

        $lower = strtolower($color);

        return in_array($lower, $allowed, true) ? $lower : null;
    }
}
