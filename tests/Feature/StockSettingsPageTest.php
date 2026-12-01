<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\ShippingSettings;
use App\Filament\Admin\Pages\StockSettings;
use App\Filament\Admin\Resources\Warehouses\Pages\ListWarehouses;
use App\Models\ShippingSetting;
use App\Models\User;
use App\Models\Warehouse;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StockSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_settings_shows_shipping_tab_by_default(): void
    {
        $this->actingAsAdmin();

        ShippingSetting::query()->create([
            'name' => 'DPD',
            'is_default' => true,
            'items_on_euroaluse' => 10,
            'euroaluse_price' => 12.5,
            'default_buffer' => 1,
        ]);

        Livewire::test(StockSettings::class)
            ->assertOk()
            ->assertSet('activeTab', 'shipping')
            ->assertSee('Shipping')
            ->assertSee('Warehouse')
            ->assertSee('Shipping providers')
            ->assertSee('DPD')
            ->assertDontSee('Email template');
    }

    public function test_stock_settings_warehouse_tab_lists_warehouses(): void
    {
        $this->actingAsAdmin();

        Warehouse::query()->create([
            'name' => 'Vilnius WH',
            'email' => 'wh@example.com',
            'is_default' => true,
        ]);

        Livewire::withQueryParams(['tab' => 'warehouse'])
            ->test(StockSettings::class)
            ->assertOk()
            ->assertSet('activeTab', 'warehouse')
            ->assertSee('Warehouses')
            ->assertSee('Vilnius WH')
            ->assertSee('wh@example.com');
    }

    public function test_shipping_settings_redirects_to_stock_settings_shipping_tab(): void
    {
        $this->actingAsAdmin();

        Livewire::test(ShippingSettings::class)
            ->assertRedirect(StockSettings::getUrl(['tab' => 'shipping']));
    }

    public function test_warehouses_list_redirects_to_stock_settings_warehouse_tab(): void
    {
        $this->actingAsAdmin();

        Livewire::test(ListWarehouses::class)
            ->assertRedirect(StockSettings::getUrl(['tab' => 'warehouse']));
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-stock-settings@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
