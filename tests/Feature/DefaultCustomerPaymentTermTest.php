<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\User;
use App\Services\DefaultCustomerPaymentTerm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DefaultCustomerPaymentTermTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_customer_payment_terms_are_set_to_thirty_days(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        Role::findOrCreate(User::ROLE_ADMIN, 'web');

        $missing = User::factory()->create([
            'email' => 'missing-term@example.com',
            'payment_term' => null,
        ]);
        $missing->assignRole(User::ROLE_CUSTOMER);

        $custom = User::factory()->create([
            'email' => 'custom-term@example.com',
            'payment_term' => 14,
        ]);
        $custom->assignRole(User::ROLE_CUSTOMER);

        $immediate = User::factory()->create([
            'email' => 'immediate-term@example.com',
            'payment_term' => 0,
        ]);
        $immediate->assignRole(User::ROLE_CUSTOMER);

        $staff = User::factory()->create([
            'email' => 'staff-term@example.com',
            'payment_term' => null,
        ]);
        $staff->assignRole(User::ROLE_ADMIN);

        $updated = app(DefaultCustomerPaymentTerm::class)->apply();

        $this->assertSame(1, $updated);
        $this->assertSame(Invoice::DEFAULT_PAYMENT_TERM_DAYS, (int) $missing->fresh()?->payment_term);
        $this->assertSame(14, (int) $custom->fresh()?->payment_term);
        $this->assertSame(0, (int) $immediate->fresh()?->payment_term);
        $this->assertNull($staff->fresh()?->payment_term);
        $this->assertSame(0, app(DefaultCustomerPaymentTerm::class)->apply());
    }
}
