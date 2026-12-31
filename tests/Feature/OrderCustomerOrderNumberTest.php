<?php

namespace Tests\Feature;

use App\Enums\InvoiceLanguage;
use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\Pages\EditOrder;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use App\Services\InvoicePdfGenerator;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderCustomerOrderNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_optional_customer_order_number(): void
    {
        $this->actingAsAdmin();

        $customer = User::factory()->create();
        $customer->assignRole(Role::findOrCreate('customer', 'web'));

        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Draft,
            'customer_order_number' => null,
        ]);

        Livewire::test(EditOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertFormFieldExists('customer_order_number')
            ->fillForm([
                'customer_order_number' => 'PO-77881',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('PO-77881', $order->fresh()->customer_order_number);
    }

    public function test_invoice_pdf_data_includes_customer_order_number_when_set(): void
    {
        $this->actingAsAdmin();

        $customer = User::factory()->create([
            'company_name' => 'Acme Soft Ltd',
        ]);
        $customer->assignRole(Role::findOrCreate('customer', 'web'));

        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Shipped,
            'customer_order_number' => 'CUST-ORD-42',
            'amount' => 100,
        ]);

        $admin = User::query()->where('email', 'admin-customer-order-no@example.com')->firstOrFail();

        $invoice = Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_number' => 'TEST-0001',
            'invoice_date' => now()->toDateString(),
            'upload_date' => now()->toDateString(),
            'uploaded_by' => $admin->id,
            'sum_without_vat' => 100,
            'vat' => 21,
            'sum_inc_vat' => 121,
            'paid_amount' => 0,
            'paid' => false,
        ]);

        $data = InvoicePdfGenerator::buildOrderInvoiceData(
            $order,
            $invoice,
            null,
            InvoiceLanguage::English,
        );

        $this->assertSame('CUST-ORD-42', $data['customerOrderNumber']);

        $html = view('pdf.sales-invoice', $data)->render();
        $this->assertStringContainsString('Kliento užsakymo Nr.: / Your order / PO:', $html);
        $this->assertStringContainsString('CUST-ORD-42', $html);
        $this->assertStringContainsString('PVM sąskaita faktūra / VAT invoice', $html);
        $this->assertStringContainsString('table-layout: fixed', $html);
        $this->assertStringContainsString('Apmokestinamoji vertė', $html);
        $this->assertStringContainsString('Taxable amount', $html);

        $order->forceFill(['customer_order_number' => null])->save();
        $empty = InvoicePdfGenerator::buildOrderInvoiceData(
            $order->fresh(),
            $invoice,
            null,
            InvoiceLanguage::Lithuanian,
        );
        $this->assertNull($empty['customerOrderNumber']);
        $this->assertStringNotContainsString('CUST-ORD-42', view('pdf.sales-invoice', $empty)->render());
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['email' => 'admin-customer-order-no@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
