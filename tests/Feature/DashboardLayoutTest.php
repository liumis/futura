<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Dashboard;
use App\Models\User;
use App\Services\DashboardLayout;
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
            ->assertSet('dashboardColumns.0.blocks.2.collapsed', true)
            ->call('reorderDashboardFromClient', [
                [
                    'id' => 'ops',
                    'blocks' => [
                        DashboardLayout::BLOCK_NOTES,
                        DashboardLayout::BLOCK_TASKS,
                        DashboardLayout::BLOCK_MISSING_APPROVALS,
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
}
