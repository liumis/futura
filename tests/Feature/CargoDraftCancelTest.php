<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Filament\Admin\Resources\Cargos\Pages\EditCargo;
use App\Filament\Admin\Resources\Cargos\Pages\ListCargos;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CargoDraftCancelTest extends TestCase
{
    use RefreshDatabase;

    public function test_draft_factory_order_can_be_cancelled_from_the_list(): void
    {
        $this->actingAsAdmin();

        $draft = Cargo::factory()->create([
            'status' => CargoStatus::Draft,
            'tracking' => 'DRAFT-CANCEL',
        ]);
        $ordered = Cargo::factory()->create([
            'status' => CargoStatus::Ordered,
            'tracking' => 'ORDERED-KEEP',
        ]);

        Livewire::test(ListCargos::class)
            ->assertTableActionVisible('cancelDraft', $draft)
            ->assertTableActionHidden('cancelDraft', $ordered)
            ->callTableAction('cancelDraft', $draft)
            ->assertHasNoTableActionErrors();

        $this->assertNull(Cargo::query()->find($draft->id));
        $this->assertSame(0, CargoItem::query()->where('cargo_id', $draft->id)->count());
        $this->assertNotNull(Cargo::query()->find($ordered->id));
    }

    public function test_draft_factory_order_can_be_cancelled_from_the_edit_page(): void
    {
        $this->actingAsAdmin();

        $draft = Cargo::factory()->create([
            'status' => CargoStatus::Draft,
        ]);

        Livewire::test(EditCargo::class, ['record' => $draft->getKey()])
            ->assertActionVisible('cancelDraft')
            ->assertActionHidden('delete')
            ->callAction('cancelDraft')
            ->assertHasNoActionErrors()
            ->assertRedirect();

        $this->assertNull(Cargo::query()->find($draft->id));
    }

    public function test_ordered_factory_order_keeps_delete_and_hides_cancel(): void
    {
        $this->actingAsAdmin();

        $ordered = Cargo::factory()->create([
            'status' => CargoStatus::Ordered,
        ]);

        Livewire::test(EditCargo::class, ['record' => $ordered->getKey()])
            ->assertActionHidden('cancelDraft')
            ->assertActionVisible('delete');
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');

        $admin = User::factory()->create(['email' => 'admin-cargo-draft-cancel@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
