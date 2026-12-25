<?php

namespace Tests\Feature;

use App\Models\MailTemplate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Package;
use App\Models\Product;
use App\Models\ShippingSetting;
use App\Models\User;
use App\Services\FulfillmentOrderMailer;
use App\Services\OrderPackageCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderPackageCalculatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_auto_pallet_count_from_items_on_palette(): void
    {
        $package = Package::query()->create([
            'name' => 'Standard',
            'items_on_palette' => 12,
            'total_weight' => 10,
            'plastic_weight' => 0.1,
            'cardboard_i_weight' => 0.2,
            'cardboard_ii_weight' => 0.3,
            'palette_weight' => 20,
        ]);
        ShippingSetting::query()->create([
            'name' => 'Default',
            'is_default' => true,
            'items_on_euroaluse' => 1,
            'euroaluse_price' => 0,
            'default_buffer' => 0,
        ]);

        $order = Order::factory()->create([
            'package_id' => $package->id,
            'pallet_count' => null,
        ]);
        $product = Product::factory()->create();
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 35,
        ]);

        $stats = OrderPackageCalculator::calculate($order->fresh(['orderItems', 'package']));

        $this->assertSame(35, $stats['items']);
        $this->assertSame(3, $stats['palletes']); // ceil(35/12)
        $this->assertSame(60.0, $stats['wood']); // 3 * 20
    }

    public function test_auto_pallet_count_with_20_items_on_palette(): void
    {
        $package = Package::query()->create([
            'name' => 'Euro 20',
            'items_on_palette' => 20,
            'total_weight' => 2,
            'plastic_weight' => 0.3,
            'cardboard_i_weight' => 0.4,
            'cardboard_ii_weight' => 0.3,
            'palette_weight' => 20,
        ]);

        $order = Order::factory()->create([
            'package_id' => $package->id,
            'pallet_count' => null,
        ]);
        $product = Product::factory()->create();
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 35,
        ]);

        $stats = OrderPackageCalculator::calculate($order->fresh(['orderItems', 'package']));

        $this->assertSame(35, $stats['items']);
        $this->assertSame(2, $stats['palletes']); // ceil(35/20)
        $this->assertSame(40.0, $stats['wood']); // 2 * 20
    }

    public function test_pallet_count_override_wins_over_auto(): void
    {
        $package = Package::query()->create([
            'name' => 'Standard',
            'items_on_palette' => 12,
            'total_weight' => 10,
            'plastic_weight' => 0.1,
            'cardboard_i_weight' => 0.2,
            'cardboard_ii_weight' => 0.3,
            'palette_weight' => 20,
        ]);

        $order = Order::factory()->create([
            'package_id' => $package->id,
            'pallet_count' => 2,
        ]);
        $product = Product::factory()->create();
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 35,
        ]);

        $stats = OrderPackageCalculator::calculate($order->fresh(['orderItems', 'package']));

        $this->assertSame(2, $stats['palletes']);
        $this->assertSame(40.0, $stats['wood']); // 2 * 20
    }

    public function test_fulfillment_body_includes_stack_on_pallets(): void
    {
        $body = FulfillmentOrderMailer::buildBody(
            1,
            [10 => 2],
            null,
            2,
        );

        $this->assertStringContainsString('2 roll(s) · Stack on 2 pallet(s)', $body);
        $this->assertStringContainsString('max 20/pallet', $body);
    }

    public function test_pallet_load_warning_for_overloaded_pallets(): void
    {
        $this->assertNull(OrderPackageCalculator::palletLoadWarning(20, 1));
        $this->assertNull(OrderPackageCalculator::palletLoadWarning(40, 2));

        $warn21 = OrderPackageCalculator::palletLoadWarning(21, 1);
        $this->assertNotNull($warn21);
        $this->assertStringContainsString('Needs 2 pallets', $warn21);
        $this->assertStringContainsString('starting 2nd', $warn21);

        $warn42 = OrderPackageCalculator::palletLoadWarning(42, 2);
        $this->assertNotNull($warn42);
        $this->assertStringContainsString('Needs 3 pallets', $warn42);
        $this->assertStringContainsString('starting 3rd', $warn42);

        $body = FulfillmentOrderMailer::buildBody(
            1,
            [10 => 21],
            null,
            1,
        );
        $this->assertStringContainsString('WARNING:', $body);
        $this->assertStringContainsString('starting 2nd', $body);
    }

    public function test_fulfillment_customer_block_is_name_and_shipping_without_duplicates(): void
    {
        $customer = User::factory()->create([
            'company_name' => 'SVETMAR D.O.O.',
            'name' => 'SVETMAR D.O.O.',
            'surname' => null,
            'company_shipping_address' => 'Rudeška cesta 118, Zagreb',
            'email' => 'info@svetmar.hr',
            'phone' => '+385 1 234 5678',
        ]);

        $body = FulfillmentOrderMailer::buildBody(
            1,
            [10 => 2],
            $customer,
            2,
        );

        $this->assertStringContainsString(
            "Customer\nSVETMAR D.O.O.\nRudeška cesta 118, Zagreb\ninfo@svetmar.hr\n+385 1 234 5678",
            $body,
        );
        $this->assertStringNotContainsString('Company:', $body);
        $this->assertStringNotContainsString('Customer:', $body);
        $this->assertStringNotContainsString('Customer details:', $body);
        $this->assertStringNotContainsString('Email:', $body);
        $this->assertSame(1, substr_count($body, 'SVETMAR D.O.O.'));
    }

    public function test_fulfillment_default_subject_appends_company_and_order_id(): void
    {
        ShippingSetting::query()->delete();
        $template = MailTemplate::query()->create([
            'name' => 'Fulfillment subject test',
            'subject' => 'New FuturaTextiles order to customer',
            'text' => 'Hello',
        ]);
        ShippingSetting::query()->create([
            'name' => 'Default',
            'is_default' => true,
            'items_on_euroaluse' => 1,
            'euroaluse_price' => 0,
            'default_buffer' => 0,
            'fulfillment_mail_template_id' => $template->id,
        ]);

        $customer = User::factory()->create([
            'company_name' => 'SVETMAR D.O.O.',
            'name' => 'Other',
        ]);

        $this->assertSame(
            'New FuturaTextiles order to customer | SVETMAR D.O.O. | 42',
            FulfillmentOrderMailer::defaultSubject(42, $customer),
        );
    }

    public function test_fulfillment_body_includes_order_comment(): void
    {
        $body = FulfillmentOrderMailer::buildBody(
            1,
            [10 => 2],
            null,
            2,
            'Please stack on 2 pallets and mark fragile.',
        );

        $this->assertStringContainsString('Comment:', $body);
        $this->assertStringContainsString('Please stack on 2 pallets and mark fragile.', $body);
    }

    public function test_uses_imported_product_weights_when_available(): void
    {
        $package = Package::query()->create([
            'name' => 'Standard',
            'items_on_palette' => 20,
            'total_weight' => 99,
            'plastic_weight' => 1,
            'cardboard_i_weight' => 1,
            'cardboard_ii_weight' => 1,
            'palette_weight' => 20,
        ]);

        $order = Order::factory()->create([
            'package_id' => $package->id,
            'pallet_count' => 1,
        ]);
        $product = Product::factory()->create([
            'name' => '30',
            'weight' => 1.0,
            'tube_weight' => 0.1,
            'box_weight' => 0.2,
            'bag_weight' => 0.05,
        ]);
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 2,
        ]);

        $stats = OrderPackageCalculator::calculate($order->fresh(['orderItems.product', 'package']));

        // fabric 1.0*30*2=60, tube 0.1*2=0.2 → netto 60.2 + wood 20 = 80.2
        // brutto + box 0.4 + bag 0.1 = 80.7
        $this->assertSame('product', $stats['weight_source']);
        $this->assertSame(80.2, $stats['netto']);
        $this->assertSame(80.7, $stats['brutto']);
        $this->assertSame(0.05 * 2, $stats['plastic']);
        $this->assertSame(0.2 * 2, $stats['cardboard_i']);
    }

    public function test_sales_invoice_package_lines_match_legacy_layout(): void
    {
        $order = new Order(['tracking_number' => null]);
        $stats = [
            'items' => 35,
            'packages' => 35,
            'palletes' => 2,
            'netto' => 1190.0,
            'brutto' => 1225.0,
            'plastic' => 10.5,
            'cardboard_i' => 14.0,
            'cardboard_ii' => 10.5,
            'wood' => 40.0,
        ];

        $this->assertSame(
            '35 rit. / roll. Netto 1190 kg Brutto 1225 kg',
            OrderPackageCalculator::formatTrackingLine($order, $stats),
        );
        $this->assertSame(
            'WAY-1 35 rit. / roll. Netto 1190 kg Brutto 1225 kg',
            OrderPackageCalculator::formatTrackingLine($order, $stats, packingSlipCode: 'WAY-1'),
        );
        $this->assertSame(
            'Pakavimas / Packing: 10,5 kg-plastikas / plastic; 14 kg-kartonas I / cardboard I; 10,5 kg-kartonas II / cardboard II',
            OrderPackageCalculator::formatWeightsLine($stats),
        );
    }
}
