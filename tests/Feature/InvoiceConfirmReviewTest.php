<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Invoices;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceConfirmReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_invoice_review_clears_draft_badge(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-invoice-review@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $contact = Contact::query()->create([
            'company_name' => 'Review Buyer UAB',
            'company_id' => '999002',
            'company_address' => 'Vilnius',
        ]);

        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => '5-30143143',
            'invoice_date' => '2026-10-31',
            'upload_date' => '2026-10-31',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 0,
            'sum_inc_vat' => 100,
            'is_draft' => true,
        ]);

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->set('filters.draft_status', 'draft')
            ->assertSee('Review')
            ->assertSeeHtml('wire:click="confirmInvoiceReview('.$invoice->getKey().')"')
            ->call('confirmInvoiceReview', $invoice->getKey())
            ->assertDontSeeHtml('wire:click="confirmInvoiceReview('.$invoice->getKey().')"');

        $this->assertFalse((bool) $invoice->fresh()?->is_draft);
    }
}
