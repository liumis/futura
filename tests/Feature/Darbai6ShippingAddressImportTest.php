<?php

namespace Tests\Feature;

use App\Models\CustomerShippingAddress;
use App\Models\User;
use App\Services\Darbai6ShippingAddressImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Darbai6ShippingAddressImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_shipping_addresses_matching_customers_with_default(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $match = User::factory()->create([
            'company_name' => 'UAB Match Co',
            'company_shipping_address' => null,
        ]);
        $match->assignRole(User::ROLE_CUSTOMER);

        $overlap = User::factory()->create([
            'company_name' => 'Overlap Both UAB',
            'company_vat' => 'LT123',
            'company_shipping_address' => null,
        ]);
        $overlap->assignRole(User::ROLE_CUSTOMER);

        $karmmanOnly = User::factory()->create([
            'company_name' => 'Only Karmman UAB',
            'company_code' => '111',
            'company_shipping_address' => null,
        ]);
        $karmmanOnly->assignRole(User::ROLE_CUSTOMER);

        $path = base_path('tests/Fixtures/darbai6-adresai-sample.html');
        $result = app(Darbai6ShippingAddressImporter::class)->import($path);

        $this->assertGreaterThan(0, $result['matched']);
        $this->assertNotEmpty($result['unmatched']);
        $this->assertTrue(
            collect($result['unmatched'])->contains(fn (string $n): bool => str_contains($n, 'Unknown Other'))
        );

        $match->refresh();
        $this->assertCount(2, $match->shippingAddresses);
        $this->assertSame(1, $match->shippingAddresses()->where('is_default', true)->count());
        $this->assertNotNull($match->company_shipping_address);

        $overlap->refresh();
        $addresses = $overlap->shippingAddresses()->orderBy('id')->pluck('address')->all();
        $this->assertCount(2, $addresses);
        $this->assertContains('Shared street 5, LT', $addresses);
        $this->assertContains('Futura-only warehouse 7', $addresses);
        $this->assertSame(1, $overlap->shippingAddresses()->where('is_default', true)->count());

        $karmmanOnly->refresh();
        $this->assertCount(1, $karmmanOnly->shippingAddresses);
        $this->assertTrue((bool) $karmmanOnly->shippingAddresses->first()->is_default);
        $this->assertSame('Karmman street 9', $karmmanOnly->company_shipping_address);

        // Re-import is idempotent for the same addresses.
        $again = app(Darbai6ShippingAddressImporter::class)->import($path);
        $this->assertSame(0, $again['addresses_created']);
        $this->assertSame(5, CustomerShippingAddress::query()->count());
    }

    public function test_single_address_is_marked_default_automatically(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $user = User::factory()->create(['company_name' => 'Solo Customer']);
        $user->assignRole(User::ROLE_CUSTOMER);

        $address = CustomerShippingAddress::query()->create([
            'user_id' => $user->id,
            'address' => 'Solo street 1',
            'source' => 'manual',
            'is_default' => false,
        ]);

        $this->assertTrue($address->fresh()->is_default);
        $this->assertSame('Solo street 1', $user->fresh()->company_shipping_address);
    }
}
