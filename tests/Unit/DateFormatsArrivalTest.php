<?php

namespace Tests\Unit;

use App\Support\DateFormats;
use PHPUnit\Framework\TestCase;

class DateFormatsArrivalTest extends TestCase
{
    public function test_arrival_uses_month_abbreviation_and_day(): void
    {
        $this->assertSame('NOV18', DateFormats::arrival('2026-11-18'));
        $this->assertSame('SEP21', DateFormats::arrival('2026-09-21'));
        $this->assertSame('OCT8', DateFormats::arrival('2026-10-08'));
        $this->assertSame('', DateFormats::arrival(null));
    }
}
