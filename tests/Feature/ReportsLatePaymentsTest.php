<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\OpenInvoices;
use App\Filament\Admin\Pages\ReportsLatePayments;
use App\Models\User;
use App\Services\OpenInvoicesReportBuilder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReportsLatePaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_late_payments_page_redirects_to_open_invoices(): void
    {
        $this->actingAsAdmin();

        $this->get('/reports-late-payments')
            ->assertRedirect(OpenInvoices::getUrl([
                'bucket' => OpenInvoicesReportBuilder::BUCKET_LATE,
            ]));

        Livewire::test(ReportsLatePayments::class)
            ->assertRedirect(OpenInvoices::getUrl([
                'bucket' => OpenInvoicesReportBuilder::BUCKET_LATE,
            ]));
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-late-payments@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
