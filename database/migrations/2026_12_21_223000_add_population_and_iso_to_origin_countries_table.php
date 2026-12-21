<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('origin_countries', function (Blueprint $table) {
            $table->string('iso_code', 2)->nullable()->after('name');
            $table->unsignedInteger('population')->nullable()->after('iso_code');
        });

        foreach ($this->countries() as $name => [$iso, $population]) {
            DB::table('origin_countries')
                ->where('name', $name)
                ->update([
                    'iso_code' => $iso,
                    'population' => $population,
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('origin_countries', function (Blueprint $table) {
            $table->dropColumn(['iso_code', 'population']);
        });
    }

    /**
     * Approximate current populations. Editable later on the Countries list.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    private function countries(): array
    {
        return [
            'Albania' => ['AL', 2_800_000],
            'Andorra' => ['AD', 80_000],
            'Armenia' => ['AM', 3_000_000],
            'Austria' => ['AT', 9_100_000],
            'Azerbaijan' => ['AZ', 10_200_000],
            'Belarus' => ['BY', 9_100_000],
            'Belgium' => ['BE', 11_700_000],
            'Bosnia and Herzegovina' => ['BA', 3_200_000],
            'Bulgaria' => ['BG', 6_400_000],
            'Croatia' => ['HR', 3_900_000],
            'Cyprus' => ['CY', 1_300_000],
            'Czech Republic' => ['CZ', 10_900_000],
            'Denmark' => ['DK', 6_000_000],
            'Estonia' => ['EE', 1_400_000],
            'Finland' => ['FI', 5_600_000],
            'France' => ['FR', 68_000_000],
            'Georgia' => ['GE', 3_700_000],
            'Germany' => ['DE', 84_000_000],
            'Greece' => ['GR', 10_400_000],
            'Hungary' => ['HU', 9_600_000],
            'Iceland' => ['IS', 390_000],
            'India' => ['IN', 1_430_000_000],
            'Ireland' => ['IE', 5_300_000],
            'Italy' => ['IT', 59_000_000],
            'Kazakhstan' => ['KZ', 20_000_000],
            'Kosovo' => ['XK', 1_600_000],
            'Latvia' => ['LV', 1_900_000],
            'Liechtenstein' => ['LI', 40_000],
            'Lithuania' => ['LT', 2_900_000],
            'Luxembourg' => ['LU', 670_000],
            'Malta' => ['MT', 540_000],
            'Moldova' => ['MD', 2_400_000],
            'Monaco' => ['MC', 36_000],
            'Montenegro' => ['ME', 620_000],
            'Netherlands' => ['NL', 17_900_000],
            'North Macedonia' => ['MK', 1_800_000],
            'Norway' => ['NO', 5_600_000],
            'Poland' => ['PL', 36_600_000],
            'Portugal' => ['PT', 10_600_000],
            'Romania' => ['RO', 19_000_000],
            'San Marino' => ['SM', 34_000],
            'Serbia' => ['RS', 6_600_000],
            'Slovakia' => ['SK', 5_400_000],
            'Slovenia' => ['SI', 2_100_000],
            'Spain' => ['ES', 48_000_000],
            'Sweden' => ['SE', 10_600_000],
            'Switzerland' => ['CH', 8_900_000],
            'Turkey' => ['TR', 85_000_000],
            'Ukraine' => ['UA', 37_000_000],
            'United Kingdom' => ['GB', 68_000_000],
            'Vatican City' => ['VA', 800],
        ];
    }
};
