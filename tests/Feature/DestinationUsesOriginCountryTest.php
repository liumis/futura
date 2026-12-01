<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\CountriesRedirect;
use App\Filament\Admin\Resources\Destinations\Pages\CreateDestination;
use App\Filament\Admin\Resources\OriginCountries\OriginCountryResource;
use App\Models\Destination;
use App\Models\OriginCountry;
use App\Models\ShippingSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DestinationUsesOriginCountryTest extends TestCase
{
    use RefreshDatabase;

    public function test_countries_table_is_removed(): void
    {
        $this->assertFalse(Schema::hasTable('countries'));
        $this->assertTrue(Schema::hasColumn('destinations', 'origin_country_id'));
        $this->assertFalse(Schema::hasColumn('destinations', 'country_id'));
    }

    public function test_legacy_countries_url_redirects_to_origin_countries(): void
    {
        $this->actingAsAdmin();

        Livewire::test(CountriesRedirect::class)
            ->assertRedirect(OriginCountryResource::getUrl());
    }

    public function test_destination_can_be_created_with_origin_country(): void
    {
        $this->actingAsAdmin();

        $originCountry = OriginCountry::query()->firstOrCreate(['name' => 'Lithuania']);
        $provider = ShippingSetting::query()->create([
            'name' => 'Raben',
            'is_default' => true,
            'items_on_euroaluse' => 10,
            'euroaluse_price' => 12.5,
            'default_buffer' => 1,
        ]);

        Livewire::test(CreateDestination::class)
            ->fillForm([
                'shipping_setting_id' => $provider->id,
                'origin_country_id' => $originCountry->id,
                'city' => 'Vilnius',
                'postal_code' => '01100',
                'default_package_cost' => 15,
                'cost_per_kg' => 1.5,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $destination = Destination::query()->first();

        $this->assertNotNull($destination);
        $this->assertSame($originCountry->id, (int) $destination->origin_country_id);
        $this->assertSame('Vilnius', $destination->city);
        $this->assertTrue($destination->originCountry->is($originCountry));
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-origin-country-dest@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
