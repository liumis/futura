<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Notifications;
use App\Models\User;
use App\Notifications\BankStatementImportFinishedNotification;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NotificationsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_hide_own_notification_from_page(): void
    {
        Role::findOrCreate('admin');
        $user = User::factory()->create(['email' => 'admin-notifications@example.com']);
        $user->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user);

        $user->notify(new BankStatementImportFinishedNotification(
            success: true,
            duplicate: false,
            body: 'Test import finished.',
            filename: 'test.pdf',
        ));

        $notificationId = (string) $user->notifications()->value('id');
        $this->assertNotSame('', $notificationId);
        $this->assertSame(1, $user->notifications()->count());

        Livewire::test(Notifications::class)
            ->assertSee('Bank statement imported')
            ->call('deleteNotification', $notificationId)
            ->assertNotified('Notification hidden');

        $this->assertSame(0, $user->fresh()?->notifications()->count());
    }

    public function test_user_can_bulk_hide_selected_notifications(): void
    {
        Role::findOrCreate('admin');
        $user = User::factory()->create(['email' => 'admin-notifications-bulk@example.com']);
        $user->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user);

        $user->notify(new BankStatementImportFinishedNotification(
            success: true,
            duplicate: false,
            body: 'First import.',
            filename: 'a.pdf',
        ));
        $user->notify(new BankStatementImportFinishedNotification(
            success: false,
            duplicate: true,
            body: 'Second import.',
            filename: 'b.pdf',
        ));
        $user->notify(new BankStatementImportFinishedNotification(
            success: true,
            duplicate: false,
            body: 'Third import.',
            filename: 'c.pdf',
        ));

        $ids = $user->notifications()->orderBy('id')->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $this->assertCount(3, $ids);

        Livewire::test(Notifications::class)
            ->set('selected', [$ids[0], $ids[2]])
            ->call('hideSelectedNotifications')
            ->assertNotified('2 notifications hidden');

        $remaining = $user->fresh()?->notifications()->pluck('id')->map(fn ($id): string => (string) $id)->all() ?? [];
        $this->assertSame([$ids[1]], $remaining);
    }
}
