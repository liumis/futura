<?php

namespace Tests\Feature;

use App\Enums\SystemEmailType;
use App\Filament\Admin\Resources\Orders\Pages\EditOrder;
use App\Models\Order;
use App\Models\ShippingSetting;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmailToWarehouseActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_to_warehouse_action_sends_with_custom_subject(): void
    {
        Mail::fake();
        Role::findOrCreate('admin');

        /** @var User $user */
        $user = User::factory()->create();
        $user->assignRole('admin');

        SystemSetting::instance()->update([
            'email_test_mode' => false,
            'email_toggles' => SystemEmailType::defaultToggles(),
        ]);
        SystemMail::clearCache();

        ShippingSetting::query()->delete();
        ShippingSetting::query()->create([
            'name' => 'Default',
            'is_default' => true,
            'items_on_euroaluse' => 1,
            'euroaluse_price' => 0,
            'default_buffer' => 0,
            'fulfillment_warehouse_email' => 'warehouse@example.com',
        ]);

        $order = Order::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)
            ->test(EditOrder::class, ['record' => $order->getKey()])
            ->callAction('emailToWarehouse', data: [
                'to_emails' => 'warehouse@example.com',
                'cc_emails' => '',
                'email_subject' => 'Custom subject #'.$order->id,
                'email_body' => 'Body text',
            ])
            ->assertHasNoActionErrors()
            ->assertSet('warehouseEmailResult.ok', true)
            ->assertSet('warehouseEmailResult.title', 'Email sent')
            ->assertActionMounted('emailToWarehouse');

        $order->refresh();
        $this->assertNotNull($order->warehouse_email_sent_at);
        $this->assertSame('warehouse@example.com', $order->warehouse_email_sent_to);
        $this->assertStringContainsString('warehouse@example.com', (string) $order->warehouseEmailSentTooltip());
        $this->assertStringContainsString('Sent ', (string) $order->warehouseEmailSentTooltip());
    }
}