<?php

namespace Tests\Unit;

use App\Models\BusinessTripDailyAllowance;
use Database\Seeders\BusinessTripDailyAllowanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessTripDailyAllowanceEnglishNamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_allowance_has_an_english_name(): void
    {
        /** @var list<array{country: string}> $rows */
        $rows = require database_path('data/business_trip_daily_allowances.php');
        /** @var array<string, string> $names */
        $names = require database_path('data/business_trip_daily_allowances_en.php');

        $missing = array_values(array_diff(array_column($rows, 'country'), array_keys($names)));

        $this->assertSame([], $missing);
    }

    public function test_option_label_is_bilingual(): void
    {
        $this->seed(BusinessTripDailyAllowanceSeeder::class);

        $sweden = BusinessTripDailyAllowance::query()->where('country', 'Švedijos Karalystė')->firstOrFail();

        $this->assertSame('Švedijos Karalystė / Sweden', $sweden->bilingualCountry());
    }
}
