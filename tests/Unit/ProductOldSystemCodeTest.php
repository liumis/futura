<?php

namespace Tests\Unit;

use App\Models\Product;
use Tests\TestCase;

class ProductOldSystemCodeTest extends TestCase
{
    public function test_old_system_code_uses_futura_code_and_corrects_roll_length(): void
    {
        $product = new Product([
            'product_code' => 'AG102-25',
            'alternative_code' => 'AGNONA102ARCTIC30',
            'name' => '25',
        ]);

        $this->assertSame('AGNONA102ARCTIC25', $product->oldSystemCode());
    }

    public function test_dsv_code_is_not_used_as_the_old_system_code(): void
    {
        $product = new Product([
            'product_code' => 'PA101-25',
            'alternative_code' => '25229E101WHITE30',
            'name' => '25',
        ]);

        $this->assertSame('PA101-25', $product->oldSystemCode());
    }
}
