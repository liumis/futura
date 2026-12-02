<?php

namespace Tests\Feature;

use App\Enums\DirectoryContactPriority;
use App\Filament\Admin\Resources\DirectoryContacts\DirectoryContactResource;
use App\Filament\Admin\Resources\DirectoryContacts\Pages\CreateDirectoryContact;
use App\Filament\Admin\Resources\DirectoryContacts\Pages\ListDirectoryContacts;
use App\Models\DirectoryContact;
use App\Models\DirectoryContactStage;
use App\Models\OriginCountry;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DirectoryContactResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_directory_contacts_list(): void
    {
        $this->actingAsAdmin();

        Livewire::test(ListDirectoryContacts::class)
            ->assertOk()
            ->assertSee('Contacts');

        $this->assertNotNull(DirectoryContactResource::getUrl('index'));
    }

    public function test_admin_can_create_a_contact_with_persons(): void
    {
        $this->actingAsAdmin();
        $country = OriginCountry::query()->first()?->name
            ?? OriginCountry::query()->create(['name' => 'Lithuania'])->name;

        Livewire::test(CreateDirectoryContact::class)
            ->fillForm([
                'company_name' => 'Acme UAB',
                'country' => $country,
                'email' => 'info@acme.test',
                'phone' => '+37060000000',
                'last_contact' => '2026-08-20',
                'next_contact' => '2026-09-10',
                'contactPersons' => [
                    [
                        'name' => 'Jonas',
                        'surname' => 'Jonaitis',
                        'phone' => '+37061111111',
                        'email' => 'jonas@acme.test',
                        'comment' => 'Sales',
                    ],
                    [
                        'name' => 'Ona',
                        'surname' => 'Onaitė',
                        'phone' => '+37062222222',
                        'email' => 'ona@acme.test',
                        'comment' => 'Accounting',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $contact = DirectoryContact::query()->where('company_name', 'Acme UAB')->first();

        $this->assertNotNull($contact);
        $this->assertSame($country, $contact->country);
        $this->assertSame('info@acme.test', $contact->email);
        $this->assertSame('2026-08-20', $contact->last_contact?->toDateString());
        $this->assertSame('2026-09-10', $contact->next_contact?->toDateString());
        $this->assertCount(2, $contact->contactPersons);
        $this->assertDatabaseHas('directory_contact_persons', [
            'directory_contact_id' => $contact->id,
            'name' => 'Jonas',
            'surname' => 'Jonaitis',
            'email' => 'jonas@acme.test',
        ]);
        $this->assertDatabaseHas('directory_contact_persons', [
            'directory_contact_id' => $contact->id,
            'name' => 'Ona',
            'surname' => 'Onaitė',
        ]);

        Livewire::test(ListDirectoryContacts::class)
            ->assertOk()
            ->assertSee('Acme UAB')
            ->assertSee('Jonas Jonaitis')
            ->assertSee('2026-08-20')
            ->assertSee('2026-09-10');
    }

    public function test_admin_can_add_dated_comments_shown_on_the_list(): void
    {
        $this->actingAsAdmin();
        $country = OriginCountry::query()->first()?->name
            ?? OriginCountry::query()->create(['name' => 'Lithuania'])->name;
        $longComment = 'Called the warehouse about delayed leather shipment and they promised an update next week after checking stock.';

        Livewire::test(CreateDirectoryContact::class)
            ->fillForm([
                'company_name' => 'Baltic Leather',
                'country' => $country,
                'comments' => [
                    [
                        'commented_at' => '2026-08-01',
                        'comment' => 'First call.',
                    ],
                    [
                        'commented_at' => '2026-09-02',
                        'comment' => $longComment,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $contact = DirectoryContact::query()->where('company_name', 'Baltic Leather')->first();

        $this->assertNotNull($contact);
        $this->assertCount(2, $contact->comments);
        $this->assertSame('2026-09-02', $contact->latestComment?->commented_at?->toDateString());
        $this->assertSame($longComment, $contact->latestComment?->comment);

        Livewire::test(ListDirectoryContacts::class)
            ->assertOk()
            ->assertSee('2')
            ->assertSee(Str::limit($longComment, 60, '...'))
            ->assertSee($longComment);
    }

    public function test_directory_contact_cells_are_double_click_editable(): void
    {
        $this->actingAsAdmin();

        $stage = DirectoryContactStage::default();
        $otherStage = DirectoryContactStage::query()->create([
            'name' => 'Qualified',
            'sort_order' => 2,
        ]);

        $contact = DirectoryContact::query()->create([
            'company_name' => 'Edit Me UAB',
            'type' => 'Manufacturer',
            'segment' => 'Sofas',
            'priority' => DirectoryContactPriority::Low,
            'website' => 'old.example.com',
            'directory_contact_stage_id' => $stage->id,
        ]);

        $html = Livewire::test(ListDirectoryContacts::class)->html();
        foreach (['company_name', 'type', 'segment', 'priority', 'website', 'stage', 'country', 'email', 'phone', 'persons'] as $field) {
            $this->assertStringContainsString('data-ss-cell-field="'.$field.'"', $html);
        }
        $this->assertStringContainsString('data-ss-record-key="'.$contact->id.'"', $html);

        Livewire::test(ListDirectoryContacts::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Renamed UAB'], arguments: [
                'recordKey' => (string) $contact->id,
                'field' => 'company_name',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('Renamed UAB', $contact->fresh()?->company_name);

        Livewire::test(ListDirectoryContacts::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Retailer'], arguments: [
                'recordKey' => (string) $contact->id,
                'field' => 'type',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('Retailer', $contact->fresh()?->type);

        Livewire::test(ListDirectoryContacts::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Leather sofas'], arguments: [
                'recordKey' => (string) $contact->id,
                'field' => 'segment',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('Leather sofas', $contact->fresh()?->segment);

        Livewire::test(ListDirectoryContacts::class)
            ->callAction('doubleClickCellEdit', data: ['value' => DirectoryContactPriority::High->value], arguments: [
                'recordKey' => (string) $contact->id,
                'field' => 'priority',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame(DirectoryContactPriority::High, $contact->fresh()?->priority);

        Livewire::test(ListDirectoryContacts::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'https://New.Example.COM/'], arguments: [
                'recordKey' => (string) $contact->id,
                'field' => 'website',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('new.example.com', $contact->fresh()?->website);

        Livewire::test(ListDirectoryContacts::class)
            ->callAction('doubleClickCellEdit', data: ['value' => $otherStage->id], arguments: [
                'recordKey' => (string) $contact->id,
                'field' => 'stage',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame($otherStage->id, (int) $contact->fresh()?->directory_contact_stage_id);

        Livewire::test(ListDirectoryContacts::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Germany'], arguments: [
                'recordKey' => (string) $contact->id,
                'field' => 'country',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('Germany', $contact->fresh()?->country);

        Livewire::test(ListDirectoryContacts::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Alain Nu, George Fyseros'], arguments: [
                'recordKey' => (string) $contact->id,
                'field' => 'persons',
            ])
            ->assertHasNoActionErrors();

        $persons = $contact->fresh()?->contactPersons()->orderBy('id')->get() ?? collect();
        $this->assertCount(2, $persons);
        $this->assertSame('Alain Nu', $persons[0]->fullName());
        $this->assertSame('George Fyseros', $persons[1]->fullName());
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-directory-contacts@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
