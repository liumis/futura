<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\OtherSettings;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\SystemMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ResendApiKeySettingsTest extends TestCase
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

    public function test_saving_resend_key_switches_mailer_to_resend(): void
    {
        config([
            'mail.default' => 'log',
            'services.resend.key' => null,
        ]);

        Livewire::actingAs($this->admin())
            ->test(OtherSettings::class)
            ->fillForm([
                'resend_api_key' => 're_test_secret_key',
                'default_from_email' => 'info@example.com',
                'default_from_name' => 'Futura',
                'low_stock_alert_limit' => 0,
            ])
            ->call('save');

        $settings = SystemSetting::instance()->fresh();
        $this->assertTrue($settings->hasResendApiKey());
        $this->assertSame('re_test_secret_key', $settings->resend_api_key);
        $this->assertSame('resend', config('mail.default'));
        $this->assertSame('re_test_secret_key', config('services.resend.key'));
    }

    public function test_empty_resend_field_keeps_existing_key(): void
    {
        SystemSetting::instance()->update([
            'resend_api_key' => 're_keep_me',
        ]);
        SystemMail::clearCache();

        Livewire::actingAs($this->admin())
            ->test(OtherSettings::class)
            ->fillForm([
                'resend_api_key' => null,
                'clear_resend_api_key' => false,
                'default_from_email' => 'info@example.com',
                'default_from_name' => 'Futura',
                'low_stock_alert_limit' => 0,
            ])
            ->call('save');

        $this->assertSame('re_keep_me', SystemSetting::instance()->fresh()->resend_api_key);
    }

    public function test_clear_toggle_removes_resend_key(): void
    {
        SystemSetting::instance()->update([
            'resend_api_key' => 're_remove_me',
        ]);

        Livewire::actingAs($this->admin())
            ->test(OtherSettings::class)
            ->fillForm([
                'clear_resend_api_key' => true,
                'default_from_email' => 'info@example.com',
                'default_from_name' => 'Futura',
                'low_stock_alert_limit' => 0,
            ])
            ->call('save');

        $settings = SystemSetting::instance()->fresh();
        $this->assertFalse($settings->hasResendApiKey());
        $this->assertNull($settings->resend_api_key);
    }
}
