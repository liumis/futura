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

    public function test_user_can_delete_own_notification_from_page(): void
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
            ->assertNotified('Notification deleted');

        $this->assertSame(0, $user->fresh()?->notifications()->count());
    }
}
