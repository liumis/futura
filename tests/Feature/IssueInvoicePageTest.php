<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\IssueInvoice;
use App\Models\IncomeType;
use App\Models\SharepointSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IssueInvoicePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_invoice_page_loads_with_services_default(): void
    {
        Role::findOrCreate('admin');
        Role::findOrCreate('customer');

        $admin = User::factory()->create(['email' => 'admin-issue-invoice@example.com']);
        $admin->assignRole('admin');

        $customer = User::factory()->create([
            'company_name' => 'Client UAB',
            'email' => 'client-issue@example.com',
        ]);
        $customer->assignRole('customer');

        $services = IncomeType::query()->create(['name' => 'Paslaugos']);
        IncomeType::query()->create(['name' => 'Prekės']);

        SharepointSetting::instance()->update([
            'is_enabled' => true,
            'tenant_id' => 'tenant',
            'client_id' => 'client',
            'client_secret' => 'secret',
            'site_id' => 'site-1',
            'drive_id' => 'drive-1',
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->actingAs($admin);

        Livewire::test(IssueInvoice::class)
            ->assertOk()
            ->assertSet('data.income_type_id', $services->getKey())
            ->set('data.user_id', $customer->getKey())
            ->set('data.lines.0.description', 'Design work')
            ->set('data.lines.0.quantity', 1)
            ->set('data.lines.0.unit_price', 80)
            ->assertSet('data.lines.0.line_total', 80.0);
    }
}
