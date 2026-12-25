<?php

namespace Tests\Unit;

use App\Support\WorkingHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class WorkingHoursTest extends TestCase
{
    use RefreshDatabase;

    public function test_forty_eight_working_hours_skip_the_weekend(): void
    {
        $friday = Carbon::parse('2026-12-18 16:00:00', 'Europe/Vilnius');

        $expires = WorkingHours::add($friday, 48);

        $this->assertSame('2026-12-22 16:00:00', $expires->timezone('Europe/Vilnius')->format('Y-m-d H:i:s'));
    }
}
