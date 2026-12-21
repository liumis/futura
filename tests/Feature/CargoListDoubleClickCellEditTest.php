<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Filament\Admin\Resources\Cargos\Pages\ListCargos;
use App\Models\Cargo;
use App\Models\Supplier;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CargoListDoubleClickCellEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_orders_list_shows_newest_order_date_first(): void
    {
        $this->actingAsAdmin();

        $older = Cargo::factory()->create([
            'tracking' => 'OLD-ORDER',
            'date_shipped' => '2026-01-10',
            'status' => CargoStatus::Ordered,
        ]);
        $newer = Cargo::factory()->create([
            'tracking' => 'NEW-ORDER',
            'date_shipped' => '2026-11-24',
            'status' => CargoStatus::Shipped,
        ]);
        $backdatedNewerId = Cargo::factory()->create([
            'tracking' => 'BACKDATED-ORDER',
            'date_shipped' => '2026-03-01',
            'status' => CargoStatus::Ordered,
        ]);

        Livewire::test(ListCargos::class)
            ->assertCanSeeTableRecords([$newer, $backdatedNewerId, $older], inOrder: true);
    }

    public function test_warehouse_orders_list_marks_order_invoice_for_double_click_edit(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Mayur Test']);
        $cargo = Cargo::factory()->create([
            'supplier_id' => $supplier->id,
            'tracking' => '9611000190',
            'tracking_number' => 'TRACK-HIDDEN-LIST',
            'status' => CargoStatus::Ordered,
        ]);

        $html = Livewire::test(ListCargos::class)->html();

        $this->assertStringContainsString('data-ss-cell-field="tracking"', $html);
        $this->assertStringContainsString('data-ss-record-key="'.$cargo->id.'"', $html);
        $this->assertStringContainsString('Double-click to edit', $html);
        $this->assertStringContainsString('9611000190', $html);
        $this->assertStringNotContainsString('TRACK-HIDDEN-LIST', $html);
        $this->assertStringNotContainsString('tracking_number', $html);
    }

    public function test_double_click_edit_updates_order_invoice_number(): void
    {
        $this->actingAsAdmin();

        $cargo = Cargo::factory()->create([
            'tracking' => 'OLD-INV',
            'status' => CargoStatus::Confirmed,
        ]);

        Livewire::test(ListCargos::class)
            ->callAction('doubleClickCellEdit', data: [
                'value' => 'NEW-INV-123',
            ], arguments: [
                'recordKey' => (string) $cargo->id,
                'field' => 'tracking',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('NEW-INV-123', $cargo->fresh()->tracking);
    }

    public function test_received_orders_cannot_double_click_edit_order_invoice(): void
    {
        $this->actingAsAdmin();

        $cargo = Cargo::factory()->create([
            'tracking' => 'LOCKED',
            'status' => CargoStatus::Received,
        ]);

        Livewire::test(ListCargos::class)
            ->call('openDoubleClickCellEdit', (string) $cargo->id, 'tracking')
            ->assertActionNotMounted('doubleClickCellEdit');

        $this->assertSame('LOCKED', $cargo->fresh()->tracking);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');

        $admin = User::factory()->create(['email' => 'admin-cargo-cell@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
