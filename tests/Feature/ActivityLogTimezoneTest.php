<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Models\ActivityLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ActivityLogTimezoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_logs_show_lithuanian_time_and_filter_by_lithuanian_day(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['email' => 'activity-timezone-admin@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $winter = ActivityLog::query()->create([
            'user_id' => $admin->id,
            'event_key' => 'auth.login_failed',
            'description' => 'Failed login attempt: winter-timezone@example.com',
        ]);
        $winter->forceFill(['created_at' => '2026-12-22 07:59:51'])->save();

        $afterMidnight = ActivityLog::query()->create([
            'user_id' => $admin->id,
            'event_key' => 'auth.login_failed',
            'description' => 'Failed login attempt: midnight-timezone@example.com',
        ]);
        $afterMidnight->forceFill(['created_at' => '2026-12-22 22:30:00'])->save();

        Livewire::test(ListActivityLogs::class)
            ->assertOk()
            ->assertSee('2026-12-22 09:59:51')
            ->assertDontSee('2026-12-22 07:59:51')
            ->assertSee('2026-12-23 00:30:00');

        Livewire::test(ListActivityLogs::class)
            ->filterTable('created_at', [
                'from' => '2026-12-23',
                'until' => '2026-12-23',
            ])
            ->assertCanSeeTableRecords([$afterMidnight])
            ->assertCanNotSeeTableRecords([$winter]);
    }
}
