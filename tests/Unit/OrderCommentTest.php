<?php

namespace Tests\Unit;

use App\Support\OrderComment;
use PHPUnit\Framework\TestCase;

class OrderCommentTest extends TestCase
{
    public function test_merge_keeps_existing_comment_and_unique_line_notes(): void
    {
        $merged = OrderComment::merge('Warehouse please call', [
            'mark fault visible outside',
            'Warehouse please call',
            '  ',
            'Rush',
        ]);

        $this->assertSame("Warehouse please call\nmark fault visible outside\nRush", $merged);
    }

    public function test_normalize_returns_null_for_blank_values(): void
    {
        $this->assertNull(OrderComment::normalize('   '));
        $this->assertSame('Keep this', OrderComment::normalize(' Keep this '));
    }
}
