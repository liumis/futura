<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\FuturaSalesInvoicePdfImporter;
use App\Services\HistoricalOrderInvoiceReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HistoricalOrderInvoiceReconcilerTest extends TestCase
{
    use RefreshDatabase;

    public function test_merges_sales_order_with_matching_fte_invoice_order(): void
    {
        [$customer, $admin, $product] = $this->actors();

        $sales = $this->historyOrder($customer, 'HIST|VINILAS|2026-10-14', '2026-10-14', 1920, $product, 10);
        $invoiceOrder = $this->historyOrder($customer, 'HIST|VINILAS|2026-10-13|FTE0168', '2026-10-13', 1920, $product, 8);
        $this->invoice($admin, $invoiceOrder, 'FTE0168', '2026-10-13', 1920);

        $stats = app(HistoricalOrderInvoiceReconciler::class)->reconcile();

        $this->assertSame(1, $stats['merged']);
        $this->assertNull(Order::query()->find($invoiceOrder->id));
        $sales->refresh();
        $this->assertSame('HIST|VINILAS|2026-10-14|FTE0168', $sales->name);
        $this->assertSame(10, (int) $sales->orderItems()->first()?->amount);
        $this->assertSame('FTE0168', $sales->customerInvoice()?->invoice_number);
        $this->assertSame($sales->id, Invoice::query()->where('invoice_number', 'FTE0168')->value('order_id'));
    }

    public function test_does_not_merge_when_leather_products_differ(): void
    {
        [$customer, $admin, $product] = $this->actors();
        $other = Product::factory()->create(['product_code' => 'OTHER-30']);

        $sales = $this->historyOrder($customer, 'HIST|VINILAS|2026-10-12', '2026-10-12', 2073, $product, 2);
        $invoiceOrder = $this->historyOrder($customer, 'HIST|VINILAS|2026-10-09|FTE0166', '2026-10-09', 2049, $other, 1);
        $this->invoice($admin, $invoiceOrder, 'FTE0166', '2026-10-09', 2049);

        $stats = app(HistoricalOrderInvoiceReconciler::class)->reconcile();

        $this->assertSame(0, $stats['merged']);
        $this->assertNotNull(Order::query()->find($sales->id));
        $this->assertNotNull(Order::query()->find($invoiceOrder->id));
        $this->assertNull($sales->fresh()?->customerInvoice());
    }

    public function test_relinks_invoice_to_the_order_with_the_same_amount(): void
    {
        [$customer, $admin, $product] = $this->actors();
        $other = Product::factory()->create(['product_code' => 'SMALL-30']);

        $small = $this->historyOrder($customer, 'HIST|VINILAS|2026-07-20', '2026-07-20', 192, $other, 1);
        $matching = $this->historyOrder($customer, 'HIST|VINILAS|2026-07-21', '2026-07-21', 777, $product, 4);
        $this->invoice($admin, $small, 'FTE0134', '2026-07-20', 777);

        $stats = app(HistoricalOrderInvoiceReconciler::class)->reconcile();

        $this->assertSame(1, $stats['relinked']);
        $this->assertNull($small->fresh()?->customerInvoice());
        $this->assertSame('FTE0134', $matching->fresh()?->customerInvoice()?->invoice_number);
    }

    public function test_links_unlinked_invoice_when_amount_and_date_match_one_order(): void
    {
        [$customer, $admin, $product] = $this->actors();
        $order = $this->historyOrder($customer, 'HIST|VINILAS|2026-08-21', '2026-08-21', 192, $product, 1);

        Invoice::query()->create([
            'order_id' => null,
            'invoice_number' => 'FTE0145',
            'invoice_date' => '2026-08-20',
            'upload_date' => '2026-08-20',
            'uploaded_by' => $admin->id,
            'sum_without_vat' => 192,
            'vat' => 40.32,
            'sum_inc_vat' => 232.32,
            'paid_amount' => 0,
            'paid' => false,
        ]);

        $stats = app(HistoricalOrderInvoiceReconciler::class)->reconcile();

        $this->assertSame(1, $stats['linked_unlinked']);
        $this->assertSame('FTE0145', $order->fresh()?->customerInvoice()?->invoice_number);
        $this->assertSame('HIST|VINILAS|2026-08-21|FTE0145', $order->fresh()?->name);
    }

    public function test_invoice_import_reuses_existing_sales_order_instead_of_creating_a_duplicate(): void
    {
        [$customer, $admin, $product] = $this->actors();
        unset($admin);

        $sales = $this->historyOrder($customer, 'HIST|VINILAS|2026-12-20', '2026-12-20', 384, $product, 2);

        $stats = app(FuturaSalesInvoicePdfImporter::class)->importSnapshotRows([[
            'invoice_number' => 'FTE0210',
            'invoice_date' => '2026-12-21',
            'customer_code' => 'VINILAS',
            'customer_name' => 'Vinilas, UAB',
            'sum_without_vat' => 384,
            'vat' => 80.64,
            'sum_inc_vat' => 464.64,
            'lines' => [
                ['code' => (string) $product->alternative_code, 'meters' => 60],
            ],
        ]], linkBank: false);

        $this->assertSame(1, $stats['created']);
        $this->assertSame(1, $stats['orders_reused']);
        $this->assertSame(0, $stats['orders_created']);
        $this->assertSame(1, Order::query()->where('user_id', $customer->id)->count());
        $this->assertSame('FTE0210', $sales->fresh()?->customerInvoice()?->invoice_number);
        $this->assertSame(2, (int) $sales->fresh()?->orderItems()->first()?->amount);
    }

    /**
     * @return array{0: User, 1: User, 2: Product}
     */
    private function actors(): array
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $admin = User::factory()->create(['email' => 'admin-gap@example.com']);
        $customer = User::factory()->create([
            'company_name' => 'Vinilas, UAB',
            'email' => 'vinilas-gap@example.com',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $product = Product::factory()->create([
            'name' => '30',
            'product_code' => 'VIN-30',
            'alternative_code' => 'VINILASGAP30',
        ]);

        return [$customer, $admin, $product];
    }

    private function historyOrder(
        User $customer,
        string $name,
        string $date,
        float $amount,
        Product $product,
        int $rolls,
    ): Order {
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'name' => $name,
            'status' => OrderStatus::Completed,
            'amount' => $amount,
            'shipping_cost' => 0,
            'order_date' => $date,
            'stock_reserved' => false,
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => $rolls,
        ]);

        return $order;
    }

    private function invoice(User $admin, Order $order, string $number, string $date, float $net): Invoice
    {
        return Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_number' => $number,
            'invoice_date' => $date,
            'upload_date' => $date,
            'uploaded_by' => $admin->id,
            'sum_without_vat' => $net,
            'vat' => round($net * 0.21, 2),
            'sum_inc_vat' => round($net * 1.21, 2),
            'paid_amount' => 0,
            'paid' => false,
        ]);
    }
}
