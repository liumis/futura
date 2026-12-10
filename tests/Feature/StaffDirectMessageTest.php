<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\Notifications;
use App\Models\User;
use App\Notifications\DirectMessageNotification;
use App\Services\InAppNotificationPreferences;
use App\Services\StaffDirectMessageSender;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffDirectMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_EMPLOYEE, User::ROLE_CUSTOMER] as $role) {
            Role::findOrCreate($role, 'web');
        }

        InAppNotificationPreferences::clearCache();
        InAppNotificationPreferences::seedMissingDefaults();
    }

    public function test_staff_can_send_direct_message_to_other_staff(): void
    {
        Notification::fake();

        $sender = User::factory()->create(['name' => 'Ada', 'surname' => 'Admin']);
        $sender->assignRole(User::ROLE_ADMIN);

        $recipient = User::factory()->create(['name' => 'Mia', 'surname' => 'Manager']);
        $recipient->assignRole(User::ROLE_MANAGER);

        $sent = StaffDirectMessageSender::send($sender, [$recipient->id], 'Please check the Mayur cargo.');

        $this->assertSame(1, $sent);
        Notification::assertSentTo(
            $recipient,
            DirectMessageNotification::class,
            function (DirectMessageNotification $notification): bool {
                return $notification->title === 'Message from Ada Admin'
                    && $notification->body === 'Please check the Mayur cargo.';
            },
        );
    }

    public function test_recipient_with_direct_messages_off_is_skipped(): void
    {
        Notification::fake();

        $sender = User::factory()->create();
        $sender->assignRole(User::ROLE_ADMIN);

        $recipient = User::factory()->create([
            'notification_overrides' => [
                NotificationType::Direct->value => false,
            ],
        ]);
        $recipient->assignRole(User::ROLE_MANAGER);

        $sent = StaffDirectMessageSender::send($sender, [$recipient->id], 'Hello');

        $this->assertSame(0, $sent);
        Notification::assertNotSentTo($recipient, DirectMessageNotification::class);
    }

    public function test_customer_cannot_be_selected_as_recipient(): void
    {
        $sender = User::factory()->create();
        $sender->assignRole(User::ROLE_ADMIN);

        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        StaffDirectMessageSender::send($sender, [$customer->id], 'Hello customer');
    }

    public function test_notifications_page_send_action_is_available(): void
    {
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_ADMIN);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user);

        Livewire::test(Notifications::class)
            ->assertActionExists('sendDirectMessage');
    }

    public function test_dashboard_send_action_is_available(): void
    {
        $user = User::factory()->create();
        $user->assignRole(User::ROLE_ADMIN);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user);

        Livewire::test(Dashboard::class)
            ->assertActionExists('sendDirectMessage');
    }
}
