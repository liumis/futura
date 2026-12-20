<?php

namespace Tests\Feature;

use App\Enums\RegularPaymentPeriodicity;
use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Resources\RegularPayments\Pages\CreateRegularPayment;
use App\Filament\Admin\Resources\RegularPayments\Pages\ListRegularPayments;
use App\Models\RegularPayment;
use App\Models\User;
use App\Services\InAppNotificationPreferences;
use App\Services\RegularPaymentNotifier;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RegularPaymentResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_a_fixed_monthly_payment_and_periods_stop_on_the_last_payment(): void
    {
        $this->actingAsAdmin();

        Livewire::test(CreateRegularPayment::class)
            ->fillForm([
                'name' => 'Office lease',
                'payee' => 'Landlord UAB',
                'periodicity' => RegularPaymentPeriodicity::Monthly->value,
                'fixed_price' => true,
                'amount' => 1200,
                'starts_on' => '2026-01-15',
                'ends_on' => '2026-03-15',
                'notify_days_before' => 7,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $payment = RegularPayment::query()->where('name', 'Office lease')->first();

        $this->assertNotNull($payment);
        $this->assertTrue($payment->fixed_price);
        $this->assertSame(['2026-01', '2026-02', '2026-03'], $payment->periods()->pluck('period_key')->all());
        $this->assertSame(
            ['2026-01-15', '2026-02-15', '2026-03-15'],
            $payment->periods()->reorder()->orderBy('due_on')->get()->map(fn ($period) => $period->due_on?->toDateString())->all(),
        );
        $this->assertSame('1200.00', (string) $payment->periods()->first()?->amount);
    }

    public function test_variable_payment_notifies_and_the_month_amount_can_be_recorded(): void
    {
        Notification::fake();
        $admin = $this->actingAsAdmin();
        InAppNotificationPreferences::seedMissingDefaults();

        $payment = RegularPayment::query()->create([
            'name' => 'Electricity',
            'periodicity' => RegularPaymentPeriodicity::Monthly->value,
            'fixed_price' => false,
            'amount' => null,
            'starts_on' => '2026-12-01',
            'ends_on' => '2027-02-01',
            'notify_days_before' => 7,
            'is_active' => true,
            'created_by' => $admin->getKey(),
        ]);

        $period = $payment->periods()->where('period_key', '2026-12')->first();
        $this->assertNotNull($period);
        $this->assertNull($period->amount);

        $sent = RegularPaymentNotifier::run(now()->setDate(2026, 11, 26)->startOfDay());
        $this->assertGreaterThan(0, $sent);
        Notification::assertSentTo($admin, \App\Notifications\RegularPaymentNotification::class);

        $period->setRelation('regularPayment', $payment);
        $period->record(84.50, 'December invoice', true);

        $period->refresh();
        $this->assertSame('84.50', (string) $period->amount);
        $this->assertNotNull($period->recorded_at);
        $this->assertNotNull($period->paid_at);

        $this->assertSame(0, RegularPaymentNotifier::run(now()->setDate(2026, 11, 26)->startOfDay()));
    }

    public function test_dashboard_lists_an_upcoming_regular_payment(): void
    {
        $admin = $this->actingAsAdmin();

        RegularPayment::query()->create([
            'name' => 'Insurance',
            'payee' => 'Insurer',
            'periodicity' => RegularPaymentPeriodicity::Yearly->value,
            'fixed_price' => true,
            'amount' => 300,
            'starts_on' => now()->addDays(5)->toDateString(),
            'ends_on' => now()->addDays(5)->toDateString(),
            'notify_days_before' => 7,
            'is_active' => true,
            'created_by' => $admin->getKey(),
        ]);

        Livewire::test(Dashboard::class)
            ->assertOk()
            ->assertSee('Regular payments')
            ->assertSee('Insurance')
            ->assertSee('Upcoming');

        Livewire::test(ListRegularPayments::class)
            ->assertOk()
            ->assertSee('Insurance');
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create([
            'email' => 'admin-regular-payments@example.com',
            'is_active' => true,
        ]);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
