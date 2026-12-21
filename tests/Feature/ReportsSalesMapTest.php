<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Admin\Pages\ReportsSalesMap;
use App\Filament\Admin\Resources\OriginCountries\Pages\EditOriginCountry;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OriginCountry;
use App\Models\Product;
use App\Models\User;
use App\Services\SalesMapReportBuilder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReportsSalesMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_sales_map(): void
    {
        $this->actingAsAdmin();

        Livewire::test(ReportsSalesMap::class)
            ->assertOk()
            ->assertSee('Sales map')
            ->assertSee('Average meters / month')
            ->assertSee('No mapped sales in this period.')
            ->assertSee('#9ca3af', false);
    }

    public function test_map_averages_meters_and_can_scale_by_population(): void
    {
        $this->actingAsAdmin();

        $lithuania = OriginCountry::query()->where('name', 'Lithuania')->first();
        $this->assertNotNull($lithuania);
        $lithuania->update(['population' => 2_000_000]);

        $this->seedSale('LT Buyer', 'Lithuania', '25', 2, now()->startOfMonth());
        $this->seedSale('LT Buyer 2', 'Lietuva', '25', 2, now()->startOfMonth()->addDays(2));

        $report = SalesMapReportBuilder::build(
            now()->startOfMonth()->toDateString(),
            now()->endOfMonth()->toDateString(),
            SalesMapReportBuilder::METRIC_AVG_METERS,
        );

        $this->assertCount(1, $report['countries']);
        $this->assertSame('Lithuania', $report['countries'][0]['name']);
        $this->assertSame('LT', $report['countries'][0]['iso_code']);
        $this->assertSame(100.0, $report['countries'][0]['meters']);
        $this->assertSame(100.0, $report['countries'][0]['avg_meters']);
        $this->assertSame(50.0, $report['countries'][0]['per_million']);
        $this->assertSame(100.0, $report['countries'][0]['value']);
        $this->assertSame(2, $report['countries'][0]['customers']);
        $this->assertSame(2, $report['countries'][0]['orders']);

        $perMillion = SalesMapReportBuilder::build(
            now()->startOfMonth()->toDateString(),
            now()->endOfMonth()->toDateString(),
            SalesMapReportBuilder::METRIC_PER_MILLION,
        );

        $this->assertSame(50.0, $perMillion['countries'][0]['per_million']);
        $this->assertSame(50.0, $perMillion['countries'][0]['value']);

        Livewire::test(ReportsSalesMap::class)
            ->assertSee('Lithuania')
            ->assertSee('100.00')
            ->assertSee('Avg / population (millions)')
            ->assertSee('Customers')
            ->assertSee('50.00 m / mln');
    }

    public function test_two_month_period_divides_meters_by_month_count(): void
    {
        $this->seedSale('PL Buyer', 'Poland', '20', 3, now()->startOfMonth());

        $report = SalesMapReportBuilder::build(
            now()->startOfMonth()->subMonth()->toDateString(),
            now()->endOfMonth()->toDateString(),
        );

        $this->assertSame(2, $report['months']);
        $this->assertSame(60.0, $report['countries'][0]['meters']);
        $this->assertSame(30.0, $report['countries'][0]['avg_meters']);
    }

    public function test_country_population_can_be_edited(): void
    {
        $this->actingAsAdmin();

        $country = OriginCountry::query()->where('name', 'Latvia')->first();
        $this->assertNotNull($country);

        Livewire::test(EditOriginCountry::class, ['record' => $country->getKey()])
            ->fillForm([
                'name' => 'Latvia',
                'iso_code' => 'LV',
                'population' => 1_850_000,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(1_850_000, $country->fresh()->population);
    }

    private function seedSale(string $company, string $country, string $size, int $quantity, mixed $orderDate): void
    {
        $customer = User::factory()->create([
            'company_name' => $company,
            'company_country' => $country,
        ]);
        $collection = Collection::factory()->create(['name' => 'Ferrara', 'price' => 10]);
        $color = Color::factory()->create(['collection_id' => $collection->id]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => $size,
        ]);
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed,
            'order_date' => $orderDate,
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => $quantity,
        ]);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-sales-map@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
