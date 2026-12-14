<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\BusinessTripRequests\Pages\CreateBusinessTripRequest;
use App\Models\BusinessTripDailyAllowance;
use App\Models\BusinessTripRequest;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\BusinessTripApprovalNotification;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BusinessTripApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_a_trip_notifies_the_general_manager_by_default(): void
    {
        Notification::fake();
        Mail::fake();

        [$creator, $manager] = $this->staff();
        $this->generalManager($manager);
        $traveler = Employee::query()->create(['name' => 'Jonas', 'surname' => 'Jonaitis']);
        $allowance = $this->allowance();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($creator);

        Livewire::test(CreateBusinessTripRequest::class)
            ->assertSee('unless you choose someone else')
            ->fillForm([
                'employee_id' => $traveler->getKey(),
                'business_trip_daily_allowance_id' => $allowance->getKey(),
                'date_from' => '2026-12-02',
                'date_to' => '2026-12-03',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $trip = BusinessTripRequest::query()->first();
        $this->assertNotNull($trip);
        $this->assertSame((int) $manager->getKey(), (int) $trip->confirmed_by);

        Notification::assertSentTo($manager, BusinessTripApprovalNotification::class);
        Notification::assertNotSentTo($creator, BusinessTripApprovalNotification::class);
    }

    public function test_creating_a_trip_notifies_the_chosen_approver_instead(): void
    {
        Notification::fake();
        Mail::fake();

        [$creator, $manager] = $this->staff();
        $this->generalManager($manager);
        $other = User::factory()->create([
            'name' => 'Other',
            'surname' => 'Approver',
            'email' => 'other-approver@example.com',
        ]);
        $other->assignRole('admin');

        $traveler = Employee::query()->create(['name' => 'Jonas', 'surname' => 'Jonaitis']);
        $allowance = $this->allowance();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($creator);

        Livewire::test(CreateBusinessTripRequest::class)
            ->fillForm([
                'employee_id' => $traveler->getKey(),
                'business_trip_daily_allowance_id' => $allowance->getKey(),
                'date_from' => '2026-12-02',
                'date_to' => '2026-12-03',
                'confirmed_by' => $other->getKey(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $trip = BusinessTripRequest::query()->first();
        $this->assertSame((int) $other->getKey(), (int) $trip?->confirmed_by);

        Notification::assertSentTo($other, BusinessTripApprovalNotification::class);
        Notification::assertNotSentTo($manager, BusinessTripApprovalNotification::class);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function staff(): array
    {
        Role::findOrCreate('admin');

        $creator = User::factory()->create([
            'name' => 'Creator',
            'surname' => 'Admin',
            'email' => 'creator-trip@example.com',
        ]);
        $creator->assignRole('admin');

        $manager = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'info@example.com',
        ]);
        $manager->assignRole('admin');

        return [$creator, $manager];
    }

    private function generalManager(User $user): Employee
    {
        return Employee::query()->create([
            'name' => $user->name,
            'surname' => $user->surname,
            'email' => 'deividas@example.com',
            'is_general_manager' => true,
        ]);
    }

    private function allowance(): BusinessTripDailyAllowance
    {
        return BusinessTripDailyAllowance::query()->create([
            'list_number' => 1,
            'sort_order' => 1,
            'country' => 'Švedijos Karalystė',
            'daily_rate' => 70,
        ]);
    }
}
