<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\BankStatements;
use App\Filament\Admin\Pages\Invoices;
use App\Filament\Admin\Resources\Orders\Pages\ListOrders;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ListFiltersQueryStringTest extends TestCase
{
    use RefreshDatabase;

    public function test_orders_list_accepts_filters_from_query_string(): void
    {
        $this->actingAsAdmin();

        Livewire::withQueryParams([
            'filters' => [
                'payment_status' => [
                    'value' => 'paid',
                ],
            ],
        ])
            ->test(ListOrders::class)
            ->assertSet('tableFilters.payment_status.value', 'paid');
    }

    public function test_invoices_page_keeps_filters_from_query_string(): void
    {
        $this->actingAsAdmin();

        Livewire::withQueryParams([
            'filters' => [
                'month' => 'any',
                'invoice_number' => 'FTE0201',
            ],
        ])
            ->test(Invoices::class)
            ->assertSet('filters.month', 'any')
            ->assertSet('filters.invoice_number', 'FTE0201');
    }

    public function test_bank_statements_page_keeps_filters_from_query_string(): void
    {
        $this->actingAsAdmin();

        Livewire::withQueryParams([
            'filters' => [
                'month' => 'any',
                'counterpart' => 'Vinilas, UAB',
            ],
        ])
            ->test(BankStatements::class)
            ->assertSet('filters.month', 'any')
            ->assertSet('filters.counterpart', 'Vinilas, UAB');
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        $user = User::factory()->create(['email' => 'admin-filters-qs@example.com']);
        $user->assignRole(User::ROLE_ADMIN);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user);

        return $user;
    }
}
