<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Resources\RegularPayments\Pages\CreateRegularPayment;
use App\Filament\Admin\Resources\RegularPayments\Pages\ListRegularPayments;
use App\Filament\Admin\Resources\RegularPayments\RegularPaymentResource;
use App\Models\Contact;
use App\Models\RegularPayment;
use App\Models\User;
use App\Notifications\RegularPaymentNotification;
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
                'amount' => 1200,
                'interval_months' => 1,
                'fixed_price' => true,
                'due_day' => 15,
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

    public function test_regular_payment_can_be_saved_with_a_payee_contact(): void
    {
        $this->actingAsAdmin();

        $contact = Contact::query()->create([
            'company_name' => 'Office landlord, UAB',
            'company_id' => '123456789',
            'company_address' => 'Vilnius',
        ]);

        Livewire::test(CreateRegularPayment::class)
            ->fillForm([
                'name' => 'Office lease',
                'contact_id' => $contact->getKey(),
                'amount' => 1200,
                'interval_months' => 1,
                'fixed_price' => true,
                'due_day' => 15,
                'starts_on' => '2026-01-15',
                'ends_on' => '2026-03-15',
                'notify_days_before' => 7,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $payment = RegularPayment::query()->where('name', 'Office lease')->first();

        $this->assertNotNull($payment);
        $this->assertSame($contact->getKey(), $payment->contact_id);
        $this->assertSame('Office landlord, UAB', $payment->payeeName());

        Livewire::test(CreateRegularPayment::class)
            ->assertSee('Provider')
            ->assertDontSee('Payee');

        Livewire::test(ListRegularPayments::class)
            ->assertOk()
            ->assertSee('Provider')
            ->assertSee('Office landlord, UAB');
    }

    public function test_inline_contact_create_stores_a_new_payee(): void
    {
        $this->actingAsAdmin();

        $contactId = RegularPaymentResource::createContactOption([
            'company_name' => 'New supplier, UAB',
            'company_id' => '987654321',
            'company_address' => 'Kaunas',
            'bank_account' => 'LT12 1000 0111 0100 1000',
        ]);

        $contact = Contact::query()->find($contactId);

        $this->assertNotNull($contact);
        $this->assertSame('New supplier, UAB', $contact->company_name);
        $this->assertSame('LT121000011101001000', $contact->bank_account);
    }

    public function test_every_three_months_uses_the_pay_until_day(): void
    {
        $this->actingAsAdmin();

        $payment = RegularPayment::query()->create([
            'name' => 'Quarterly rent',
            'interval_months' => 3,
            'due_day' => 31,
            'fixed_price' => true,
            'amount' => 900,
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-07-31',
            'notify_days_before' => 7,
            'is_active' => true,
        ]);

        $this->assertSame(['2026-01', '2026-04', '2026-07'], $payment->periods()->pluck('period_key')->all());
        $this->assertSame(
            ['2026-01-31', '2026-04-30', '2026-07-31'],
            $payment->periods()->reorder()->orderBy('due_on')->get()->map(fn ($period) => $period->dueDateString())->all(),
        );
    }

    public function test_variable_payment_notifies_and_the_month_amount_can_be_recorded(): void
    {
        Notification::fake();
        $admin = $this->actingAsAdmin();
        InAppNotificationPreferences::seedMissingDefaults();

        $payment = RegularPayment::query()->create([
            'name' => 'Electricity',
            'interval_months' => 1,
            'due_day' => 1,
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
        Notification::assertSentTo($admin, RegularPaymentNotification::class);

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
            'interval_months' => 12,
            'due_day' => (int) now()->addDays(5)->format('j'),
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
