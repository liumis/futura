<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Contacts\Pages\ListContacts;
use App\Models\Contact;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContactListDoubleClickCellEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_contacts_list_marks_text_fields_for_double_click_edit(): void
    {
        $this->actingAsAdmin();

        $contact = Contact::query()->create([
            'company_name' => 'Acme UAB',
            'company_id' => '123456789',
            'company_address' => 'Vilnius',
            'payment_term' => 14,
        ]);

        $html = Livewire::test(ListContacts::class)->html();

        foreach ([
            'company_name',
            'company_id',
            'company_vat',
            'bank_account',
            'company_country',
            'payment_term',
        ] as $field) {
            $this->assertStringContainsString('data-ss-cell-field="'.$field.'"', $html);
        }

        $this->assertStringContainsString('data-ss-record-key="'.$contact->id.'"', $html);
        $this->assertStringContainsString('Double-click to edit', $html);
    }

    public function test_double_click_edit_updates_payment_term(): void
    {
        $this->actingAsAdmin();

        $contact = Contact::query()->create([
            'company_name' => 'Term Co',
            'company_id' => '998877665',
            'company_address' => 'Kaunas',
            'payment_term' => 7,
        ]);

        Livewire::test(ListContacts::class)
            ->callAction('doubleClickCellEdit', data: [
                'value' => '30',
            ], arguments: [
                'recordKey' => (string) $contact->id,
                'field' => 'payment_term',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(30, (int) $contact->fresh()?->payment_term);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');

        $admin = User::factory()->create(['email' => 'admin-contact-cell@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
