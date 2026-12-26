<?php

namespace Tests\Unit;

use App\Support\CustomerVisibleStock;
use PHPUnit\Framework\TestCase;

class CustomerVisibleStockTest extends TestCase
{
    public function test_items_up_to_five_stay_exact_and_above_five_become_five_plus(): void
    {
        $this->assertSame('0', CustomerVisibleStock::itemsLabel(0));
        $this->assertSame('5', CustomerVisibleStock::itemsLabel(5));
        $this->assertSame('5+', CustomerVisibleStock::itemsLabel(6));
        $this->assertSame('5+', CustomerVisibleStock::itemsLabel(18));
        $this->assertSame(3, CustomerVisibleStock::orderableItems(3));
        $this->assertSame(5, CustomerVisibleStock::orderableItems(5));
        $this->assertSame(5, CustomerVisibleStock::orderableItems(12));
    }

    public function test_quick_order_detail_masks_stock_above_five(): void
    {
        $line = CustomerVisibleStock::maskQuickOrderLine([
            'matched' => true,
            'amount' => 2,
            'size_meters' => 30.0,
            'stock' => 12,
            'warning' => '',
        ]);

        $this->assertSame('2 rit × 30 m = 60 m · stock 5+', $line['detail']);
        $this->assertSame(12, $line['stock']);
    }
}
