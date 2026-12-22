<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Filament\Admin\Pages\Stock;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StockIncomingColumnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_stock_shows_incoming_shipment_columns_and_total(): void
    {
        $this->actingAsAdmin();

        $product = Product::factory()->create([
            'name' => '25',
            'product_code' => 'STOCK-INCOMING',
            'current_amount' => 3,
        ]);

        $incoming = Cargo::query()->create([
            'tracking' => '9611000208',
            'status' => CargoStatus::Shipped,
            'date_shipped' => '2026-11-01',
            'estimated_arrival' => '2026-11-17',
        ]);
        CargoItem::query()->create([
            'cargo_id' => $incoming->id,
            'product_id' => $product->id,
            'amount' => 32,
            'self_cost' => 0,
        ]);

        $received = Cargo::query()->create([
            'tracking' => '9611000188',
            'status' => CargoStatus::Received,
            'date_shipped' => '2026-09-01',
            'estimated_arrival' => '2026-10-23',
        ]);
        CargoItem::query()->create([
            'cargo_id' => $received->id,
            'product_id' => $product->id,
            'amount' => 10,
            'self_cost' => 0,
        ]);

        Livewire::test(Stock::class)
            ->assertOk()
            ->assertSee('CODE')
            ->assertSee('DESCRIPTION')
            ->assertSee('Stock (m)')
            ->assertSee('9611000208')
            ->assertSee('Total incoming')
            ->assertSee('Total incoming (m)')
            ->assertDontSee('9611000188')
            ->assertCanSeeTableRecords([$product])
            ->assertTableColumnStateSet('incoming_'.$incoming->id, 800.0, $product)
            ->assertTableColumnStateSet('incoming_total', 800.0, $product)
            ->assertSee('800');
    }

    public function test_current_stock_excel_export_includes_incoming_columns(): void
    {
        $this->actingAsAdmin();

        $product = Product::factory()->create([
            'name' => '25',
            'product_code' => 'STOCK-INCOMING-XLS',
            'current_amount' => 1,
        ]);

        $cargo = Cargo::query()->create([
            'tracking' => 'AIR 141226',
            'status' => CargoStatus::Confirmed,
            'date_shipped' => '2026-12-01',
            'estimated_arrival' => '2026-12-14',
        ]);
        CargoItem::query()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 32,
            'self_cost' => 0,
        ]);

        $response = Livewire::test(Stock::class)
            ->instance()
            ->exportStockExcel();

        $this->assertNotNull($response);

        ob_start();
        $response->sendContent();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('AIR 141226', $html);
        $this->assertStringContainsString('Total incoming', $html);
        $this->assertStringContainsString('STOCK-INCOMING-XLS', $html);
        $this->assertStringContainsString('800', $html);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');

        $admin = User::factory()->create(['email' => 'admin-stock-incoming@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
