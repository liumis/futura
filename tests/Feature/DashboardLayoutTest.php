<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Dashboard;
use App\Models\Reservation;
use App\Models\User;
use App\Services\DashboardLayout;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardLayoutTest extends TestCase
{
    use RefreshDatabase;

    private function staffUser(): User
    {
        Role::findOrCreate('admin');

        /** @var User $user */
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_defaults_include_all_blocks_once(): void
    {
        $defaults = DashboardLayout::defaults();
        $ids = collect($defaults)
            ->flatMap(fn (array $column) => collect($column['blocks'])->pluck('id'))
            ->all();

        $this->assertCount(3, $defaults);
        $this->assertSame(DashboardLayout::blockIds(), array_values($ids));
    }

    public function test_defaults_assign_semantic_backgrounds(): void
    {
        $blocks = collect(DashboardLayout::defaults())
            ->flatMap(fn (array $column) => $column['blocks'])
            ->keyBy('id');

        $this->assertSame('#E4EDF7', $blocks[DashboardLayout::BLOCK_TASKS]['background']);
        $this->assertSame('#E5EAF5', $blocks[DashboardLayout::BLOCK_ORDERS]['background']);
        $this->assertSame('#EDE8F4', $blocks[DashboardLayout::BLOCK_NOTIFICATIONS]['background']);
        $this->assertSame('#E3F0EC', $blocks[DashboardLayout::BLOCK_CARGOS]['background']);
        $this->assertContains('#E4EDF7', DashboardLayout::backgroundPresets());
    }

    public function test_starter_layout_order_and_limits_favour_first_viewport(): void
    {
        $defaults = DashboardLayout::defaults();

        $this->assertSame(
            [
                DashboardLayout::BLOCK_MISSING_APPROVALS,
                DashboardLayout::BLOCK_NEW_DOCUMENTS,
                DashboardLayout::BLOCK_TASKS,
                DashboardLayout::BLOCK_NOTES,
            ],
            array_column($defaults[0]['blocks'], 'id'),
        );
        $this->assertSame(
            [
                DashboardLayout::BLOCK_CARGOS,
                DashboardLayout::BLOCK_CONTACTS,
                DashboardLayout::BLOCK_NEVER_CONTACTS,
                DashboardLayout::BLOCK_LAST_CONTACTS,
            ],
            array_column($defaults[1]['blocks'], 'id'),
        );
        $this->assertSame(
            [
                DashboardLayout::BLOCK_NOTIFICATIONS,
                DashboardLayout::BLOCK_ORDERS,
                DashboardLayout::BLOCK_RESERVATIONS,
                DashboardLayout::BLOCK_STOCK_ALERTS,
                DashboardLayout::BLOCK_REGULAR_PAYMENTS,
                DashboardLayout::BLOCK_MY_LATE_PAYMENTS,
                DashboardLayout::BLOCK_CUSTOMER_LATE_PAYMENTS,
            ],
            array_column($defaults[2]['blocks'], 'id'),
        );

        $limits = collect($defaults)->flatMap(fn (array $col) => $col['blocks'])->keyBy('id');
        $this->assertSame(8, $limits[DashboardLayout::BLOCK_ORDERS]['limit']);
        $this->assertSame(8, $limits[DashboardLayout::BLOCK_NOTIFICATIONS]['limit']);
        $this->assertSame(6, $limits[DashboardLayout::BLOCK_LAST_CONTACTS]['limit']);
        $this->assertSame(5, $limits[DashboardLayout::BLOCK_CARGOS]['limit']);
    }

    public function test_outdated_saved_layout_falls_back_to_starter_until_user_saves(): void
    {
        $user = $this->staffUser();
        $user->forceFill([
            'dashboard_layout' => [
                'columns' => [
                    [
                        'id' => 'old',
                        'blocks' => [
                            ['id' => DashboardLayout::BLOCK_ORDERS, 'collapsed' => false, 'background' => null],
                        ],
                    ],
                ],
            ],
        ])->save();

        $layout = DashboardLayout::forUser($user->fresh());
        $this->assertSame(DashboardLayout::defaults(), $layout);
        $this->assertSame(
            DashboardLayout::BLOCK_NOTIFICATIONS,
            $layout[2]['blocks'][0]['id'],
        );

        DashboardLayout::save($user->fresh(), $layout);
        $this->assertSame(
            DashboardLayout::LAYOUT_VERSION,
            (int) ($user->fresh()->dashboard_layout['version'] ?? 0),
        );
    }

    public function test_toggle_collapsed_persists_per_user(): void
    {
        $user = $this->staffUser();

        $layout = DashboardLayout::toggleCollapsed($user, DashboardLayout::BLOCK_TASKS, true);
        $tasks = collect($layout)->flatMap(fn (array $col) => $col['blocks'])
            ->firstWhere('id', DashboardLayout::BLOCK_TASKS);

        $this->assertTrue($tasks['collapsed']);
        $this->assertTrue(DashboardLayout::collapsedMap($user->fresh())[DashboardLayout::BLOCK_TASKS]);
    }

    public function test_save_reorders_columns_and_blocks(): void
    {
        $user = $this->staffUser();

        $saved = DashboardLayout::save($user, [
            [
                'id' => 'stock',
                'blocks' => [
                    ['id' => DashboardLayout::BLOCK_STOCK_ALERTS, 'collapsed' => true],
                    ['id' => DashboardLayout::BLOCK_ORDERS, 'collapsed' => false],
                ],
            ],
            [
                'id' => 'ops',
                'blocks' => [
                    ['id' => DashboardLayout::BLOCK_TASKS, 'collapsed' => false],
                ],
            ],
        ]);

        $this->assertSame('stock', $saved[0]['id']);
        $this->assertSame(
            [DashboardLayout::BLOCK_STOCK_ALERTS, DashboardLayout::BLOCK_ORDERS],
            array_column($saved[0]['blocks'], 'id')
        );
        $this->assertTrue($saved[0]['blocks'][0]['collapsed']);

        $ids = collect($saved)->flatMap(fn (array $column) => collect($column['blocks'])->pluck('id'))->all();
        $this->assertContains(DashboardLayout::BLOCK_MISSING_APPROVALS, $ids);
        $this->assertCount(count(DashboardLayout::blockIds()), $ids);
    }

    public function test_dashboard_livewire_can_toggle_and_save_layout(): void
    {
        $user = $this->staffUser();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('toggleDashboardBlock', DashboardLayout::BLOCK_NOTES)
            ->assertSet('dashboardColumns.0.blocks.3.collapsed', true)
            ->call('reorderDashboardFromClient', [
                [
                    'id' => 'ops',
                    'blocks' => [
                        DashboardLayout::BLOCK_NOTES,
                        DashboardLayout::BLOCK_TASKS,
                        DashboardLayout::BLOCK_MISSING_APPROVALS,
                        DashboardLayout::BLOCK_NEW_DOCUMENTS,
                    ],
                ],
                [
                    'id' => 'rest',
                    'blocks' => array_values(array_diff(
                        DashboardLayout::blockIds(),
                        [
                            DashboardLayout::BLOCK_NOTES,
                            DashboardLayout::BLOCK_TASKS,
                            DashboardLayout::BLOCK_MISSING_APPROVALS,
                            DashboardLayout::BLOCK_NEW_DOCUMENTS,
                        ]
                    )),
                ],
            ])
            ->call('saveDashboardLayout')
            ->assertSet('customizingDashboard', false);

        $layout = DashboardLayout::forUser($user->fresh());
        $this->assertSame(DashboardLayout::BLOCK_NOTES, $layout[0]['blocks'][0]['id']);
        $this->assertTrue($layout[0]['blocks'][0]['collapsed']);
    }

    public function test_block_background_persists_per_user_and_survives_reorder(): void
    {
        $user = $this->staffUser();

        $layout = DashboardLayout::setBackground($user, DashboardLayout::BLOCK_TASKS, '#eef3f8');
        $tasks = collect($layout)->flatMap(fn (array $col) => $col['blocks'])
            ->firstWhere('id', DashboardLayout::BLOCK_TASKS);

        $this->assertSame('#EEF3F8', $tasks['background']);
        $this->assertSame('#EEF3F8', DashboardLayout::backgroundMap($user->fresh())[DashboardLayout::BLOCK_TASKS]);

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('setDashboardBlockBackground', DashboardLayout::BLOCK_ORDERS, '#F8F0F2')
            ->call('reorderDashboardFromClient', [
                [
                    'id' => 'ops',
                    'blocks' => [
                        DashboardLayout::BLOCK_ORDERS,
                        DashboardLayout::BLOCK_TASKS,
                    ],
                ],
                [
                    'id' => 'rest',
                    'blocks' => array_values(array_diff(
                        DashboardLayout::blockIds(),
                        [DashboardLayout::BLOCK_ORDERS, DashboardLayout::BLOCK_TASKS]
                    )),
                ],
            ])
            ->call('saveDashboardLayout');

        $saved = DashboardLayout::forUser($user->fresh());
        $this->assertSame(DashboardLayout::BLOCK_ORDERS, $saved[0]['blocks'][0]['id']);
        $this->assertSame('#F8F0F2', $saved[0]['blocks'][0]['background']);
        $this->assertSame('#EEF3F8', $saved[0]['blocks'][1]['background']);
    }

    public function test_normalize_background_rejects_invalid_and_treats_white_as_default(): void
    {
        $this->assertNull(DashboardLayout::normalizeBackground('#fff'));
        $this->assertNull(DashboardLayout::normalizeBackground('#FFFFFF'));
        $this->assertNull(DashboardLayout::normalizeBackground('not-a-color'));
        $this->assertSame('#AABBCC', DashboardLayout::normalizeBackground('#aAbBcC'));
        $this->assertSame('#AABBCC', DashboardLayout::normalizeBackground('#abc'));
    }

    public function test_block_limit_persists_and_clamps(): void
    {
        $user = $this->staffUser();

        $this->assertSame(8, DashboardLayout::defaultLimitFor(DashboardLayout::BLOCK_ORDERS));
        $this->assertSame(3, DashboardLayout::normalizeLimit(1, DashboardLayout::BLOCK_ORDERS));
        $this->assertSame(50, DashboardLayout::normalizeLimit(999, DashboardLayout::BLOCK_ORDERS));

        $saved = DashboardLayout::save($user, [
            [
                'id' => 'activity',
                'blocks' => [
                    [
                        'id' => DashboardLayout::BLOCK_ORDERS,
                        'collapsed' => false,
                        'limit' => 7,
                    ],
                ],
            ],
        ]);

        $orders = collect($saved)->flatMap(fn (array $col) => $col['blocks'])
            ->firstWhere('id', DashboardLayout::BLOCK_ORDERS);

        $this->assertSame(7, $orders['limit']);
        $this->assertSame(7, DashboardLayout::limitMap($user->fresh())[DashboardLayout::BLOCK_ORDERS]);
    }

    public function test_dashboard_lists_newest_reservations(): void
    {
        $user = $this->staffUser();

        $customer = User::factory()->create([
            'company_name' => 'Reserve Co',
            'email' => 'reserve-dash@example.com',
        ]);

        $older = Reservation::factory()->create([
            'user_id' => $customer->id,
            'amount' => 10,
        ]);
        $older->forceFill(['created_at' => now()->subDay()])->save();

        $newer = Reservation::factory()->create([
            'user_id' => $customer->id,
            'amount' => 25,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $page = Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->assertOk()
            ->assertSee('Reservations')
            ->assertSee('Reserve Co');

        $rows = $page->instance()->getNewReservations();
        $this->assertSame($newer->id, $rows->first()['reservation']->id);
        $this->assertTrue($rows->contains(
            fn (array $row): bool => $row['reservation']->is($older),
        ));
    }
}
