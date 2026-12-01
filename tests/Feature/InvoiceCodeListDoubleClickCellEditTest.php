<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\InvoiceCodes\Pages\ListInvoiceCodes;
use App\Models\InvoiceCode;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceCodeListDoubleClickCellEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoice_codes_list_supports_double_click_name_edit(): void
    {
        $this->actingAsAdmin();

        $code = InvoiceCode::query()->create([
            'code' => '111',
            'name' => 'Plėtros darbai',
        ]);

        $html = Livewire::test(ListInvoiceCodes::class)->html();
        $this->assertStringContainsString('data-ss-cell-field="name"', $html);
        $this->assertStringContainsString('data-ss-record-key="'.$code->getKey().'"', $html);

        Livewire::test(ListInvoiceCodes::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Plėtros darbų pavadinimas'], arguments: [
                'recordKey' => (string) $code->getKey(),
                'field' => 'name',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Plėtros darbų pavadinimas', $code->fresh()?->name);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-invoice-codes-cell@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
