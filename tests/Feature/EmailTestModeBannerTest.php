<?php

namespace Tests\Feature;

use App\Enums\SystemEmailType;
use App\Filament\Admin\Pages\OtherSettings;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\EmailTestMode;
use App\Services\SystemMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmailTestModeBannerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        Role::findOrCreate('admin');

        /** @var User $user */
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_banner_null_when_all_types_enabled(): void
    {
        SystemSetting::instance()->update([
            'email_test_mode' => false,
            'email_toggles' => SystemEmailType::defaultToggles(),
        ]);
        SystemMail::clearCache();

        $this->assertNull(EmailTestMode::bannerMessage());
    }

    public function test_banner_lists_sending_types_when_partially_disabled(): void
    {
        $toggles = SystemEmailType::defaultToggles();
        $toggles[SystemEmailType::FulfillmentOrder->value] = false;

        SystemSetting::instance()->update([
            'email_test_mode' => false,
            'email_toggles' => $toggles,
        ]);
        SystemMail::clearCache();

        $message = EmailTestMode::bannerMessage();
        $this->assertNotNull($message);
        $this->assertStringContainsString('Some emails are in test mode', (string) $message);
        $this->assertStringContainsString('are sending', (string) $message);
        $this->assertStringContainsString(SystemEmailType::Invoice->label(), (string) $message);
        $this->assertStringNotContainsString(SystemEmailType::FulfillmentOrder->label(), (string) $message);
    }

    public function test_global_test_mode_banner_blocks_everything(): void
    {
        SystemSetting::instance()->update([
            'email_test_mode' => true,
            'email_toggles' => SystemEmailType::defaultToggles(),
        ]);
        SystemMail::clearCache();

        $this->assertSame(
            'Emails are in test mode — nothing is sending',
            EmailTestMode::bannerMessage()
        );
    }

    public function test_saving_global_test_mode_turns_all_types_off(): void
    {
        $user = $this->admin();

        // UI turns every type off when global is enabled; persist that state.
        $fill = [
            'email_test_mode' => true,
            'default_from_email' => 'info@example.com',
            'default_from_name' => 'Futura',
            'low_stock_alert_limit' => 0,
        ];
        foreach (SystemEmailType::cases() as $type) {
            $fill['email_toggle_'.$type->value] = false;
        }

        Livewire::actingAs($user)
            ->test(OtherSettings::class)
            ->fillForm($fill)
            ->call('save');

        $settings = SystemSetting::instance()->fresh();
        $this->assertTrue((bool) $settings->email_test_mode);
        $this->assertNotContains(true, array_values($settings->emailToggles()));
    }

    public function test_enabling_global_in_form_clears_type_toggles(): void
    {
        $user = $this->admin();

        $component = Livewire::actingAs($user)->test(OtherSettings::class);

        foreach (SystemEmailType::cases() as $type) {
            $component->assertFormSet([
                'email_toggle_'.$type->value => true,
            ]);
        }

        $component
            ->set('data.email_test_mode', true)
            ->assertFormSet([
                'email_test_mode' => true,
                'email_toggle_'.SystemEmailType::Invoice->value => false,
                'email_toggle_'.SystemEmailType::FulfillmentOrder->value => false,
            ]);
    }

    public function test_saving_any_type_on_turns_global_test_mode_off(): void
    {
        $user = $this->admin();
        $fill = [
            'email_test_mode' => true,
            'default_from_email' => 'info@example.com',
            'default_from_name' => 'Futura',
            'low_stock_alert_limit' => 0,
        ];
        foreach (SystemEmailType::cases() as $type) {
            $fill['email_toggle_'.$type->value] = false;
        }
        $fill['email_toggle_'.SystemEmailType::Invoice->value] = true;

        Livewire::actingAs($user)
            ->test(OtherSettings::class)
            ->fillForm($fill)
            ->call('save');

        $settings = SystemSetting::instance()->fresh();
        $this->assertFalse((bool) $settings->email_test_mode);
        $this->assertTrue($settings->emailToggles()[SystemEmailType::Invoice->value]);
    }
}
