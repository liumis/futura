<?php

namespace Tests\Feature;

use App\Enums\BusinessTripPaymentStatus;
use App\Enums\BusinessTripRequestStatus;
use App\Filament\Admin\Resources\BusinessTripRequests\Pages\ListBusinessTripRequests;
use App\Models\BusinessTripDailyAllowance;
use App\Models\BusinessTripRequest;
use App\Models\Employee;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BusinessTripOrderPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_unconfirmed_trip_order_pdf_is_visible(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-trip-order@example.com']);
        $admin->assignRole('admin');

        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'position' => 'Direktorius',
            'position_en' => 'Director',
        ]);
        $allowance = BusinessTripDailyAllowance::query()->create([
            'list_number' => 1,
            'sort_order' => 1,
            'country' => 'Švedijos Karalystė',
            'country_en' => 'Sweden',
            'daily_rate' => 70,
        ]);
        $trip = BusinessTripRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'business_trip_daily_allowance_id' => $allowance->getKey(),
            'country_name' => 'Švedijos Karalystė',
            'daily_rate' => 70,
            'date_from' => '2026-12-02',
            'date_to' => '2026-12-03',
            'calendar_days' => 2,
            'payable_units' => 2,
            'amount' => 140,
            'purpose' => 'Customer visit',
            'status' => BusinessTripRequestStatus::New,
            'payment_status' => BusinessTripPaymentStatus::Unpaid,
        ]);

        $this->assertNull($trip->confirmed_at);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $url = route('business-trip-requests.order', $trip);

        Livewire::test(ListBusinessTripRequests::class)
            ->assertSee('Order')
            ->assertSee($url);

        $response = $this->get($url);
        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }
}
