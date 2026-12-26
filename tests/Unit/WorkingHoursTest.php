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

    public function test_remaining_working_time_pauses_on_the_weekend(): void
    {
        $friday = Carbon::parse('2026-12-18 16:00:00', 'Europe/Vilnius');
        $expires = WorkingHours::add($friday, 48);
        $saturday = Carbon::parse('2026-12-19 12:00:00', 'Europe/Vilnius');
        $tuesdayMorning = Carbon::parse('2026-12-22 15:00:00', 'Europe/Vilnius');

        $this->assertSame(48 * 3600, WorkingHours::remainingSeconds($expires, $friday));
        $this->assertSame(40 * 3600, WorkingHours::remainingSeconds($expires, $saturday));
        $this->assertSame('1 h', WorkingHours::remainingLabel($expires, $tuesdayMorning));
    }
}
