<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Admin\Pages\ReportsForecast;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReportsForecastPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_forecast_page(): void
    {
        $this->actingAsAdmin();

        Livewire::test(ReportsForecast::class)
            ->assertOk()
            ->assertSee('Stock forecast')
            ->assertSee('Forecast summary')
            ->assertSee('Lookback')
            ->assertSee('Horizon')
            ->assertSee('forecastChartPage', false)
            ->assertSee('No forecast data to chart for these filters.');
    }

    public function test_admin_panel_loads_chart_js_for_forecast_page(): void
    {
        $this->assertStringContainsString(
            ReportsForecast::class,
            file_get_contents(app_path('Providers/Filament/AdminPanelProvider.php')),
        );
    }

    public function test_forecast_supports_double_click_edits_for_collection_and_color(): void
    {
        $this->actingAsAdmin();
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $customer = User::factory()->create([
            'company_name' => 'Forecast Cell Customer',
            'is_stable_forecast' => false,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $other = Collection::factory()->create(['name' => 'Paloma']);
        $color = Color::factory()->create([
            'collection_id' => $collection->getKey(),
            'color_code' => '104',
            'color_name' => 'Oatmeal',
            'recommended_stock' => 0,
            'default_order' => 0,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->getKey(),
            'name' => '30',
            'current_amount' => 0,
        ]);

        $order = Order::query()->create([
            'user_id' => $customer->getKey(),
            'status' => OrderStatus::Completed,
            'order_date' => now()->subDays(5)->toDateString(),
            'amount' => 0,
            'shipping_cost' => 0,
            'stock_reserved' => false,
        ]);
        OrderItem::query()->create([
            'order_id' => $order->getKey(),
            'product_id' => $product->getKey(),
            'amount' => 10,
        ]);

        $html = Livewire::test(ReportsForecast::class)
            ->set('data.only_needs_order', false)
            ->html();

        $this->assertStringContainsString('data-ss-cell-field="collection"', $html);
        $this->assertStringContainsString('data-ss-cell-field="color_code"', $html);
        $this->assertStringContainsString('data-ss-cell-field="color_name"', $html);
        $this->assertStringContainsString('data-ss-record-key="'.$color->getKey().'"', $html);

        Livewire::test(ReportsForecast::class)
            ->callAction('doubleClickCellEdit', data: ['value' => $other->getKey()], arguments: [
                'recordKey' => (string) $color->getKey(),
                'field' => 'collection',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame((int) $other->getKey(), (int) $color->fresh()?->collection_id);

        Livewire::test(ReportsForecast::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Cobblestone'], arguments: [
                'recordKey' => (string) $color->getKey(),
                'field' => 'color_name',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('Cobblestone', $color->fresh()?->color_name);

        Livewire::test(ReportsForecast::class)
            ->callAction('doubleClickCellEdit', data: ['value' => '111'], arguments: [
                'recordKey' => (string) $color->getKey(),
                'field' => 'color_code',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('111', $color->fresh()?->color_code);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-forecast@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
