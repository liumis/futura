<?php

namespace Database\Seeders;

use App\Models\VatRate;
use Illuminate\Database\Seeder;

class VatRateSeeder extends Seeder
{
    /**
     * @var list<array{classificator: string, rate: float|null, description: string}>
     */
    private const RATES = [
        ['classificator' => 'NEOBJ.', 'rate' => null, 'description' => 'Ne PVM objektas'],
        ['classificator' => 'PVM1', 'rate' => 21.0, 'description' => 'Pridėtinės vertės mok. 21%'],
        ['classificator' => 'PVM100', 'rate' => 0.0, 'description' => 'Kiti atvejai 0%'],
        ['classificator' => 'PVM12', 'rate' => 0.0, 'description' => 'Prekių eksportas 0%'],
        ['classificator' => 'PVM13', 'rate' => 0.0, 'description' => 'Į ES teikiamos prekės 0%'],
        ['classificator' => 'PVM14', 'rate' => 0.0, 'description' => 'Kiti PVM apmok.sand. 0%'],
        ['classificator' => 'PVM15', 'rate' => 0.0, 'description' => 'Į ES teikiamos prekės už Lietuvos ribų 0%'],
        ['classificator' => 'PVM16', 'rate' => 21.0, 'description' => 'Pridėtinės vertės mok. 21%'],
        ['classificator' => 'PVM2', 'rate' => 9.0, 'description' => 'Pridėtinės vertės mok. 9%'],
        ['classificator' => 'PVM20', 'rate' => 21.0, 'description' => 'Įsigytos pasl. išskyrus ES 21%'],
        ['classificator' => 'PVM21', 'rate' => 21.0, 'description' => 'Įsigytos pasl. iš ES 21%'],
        ['classificator' => 'PVM25', 'rate' => 21.0, 'description' => 'Atvirkštinis PVM 21%'],
        ['classificator' => 'PVM41', 'rate' => 0.0, 'description' => 'Įsigytos pasl. iš ES, kurių pirk. neapskaičiuoja 0%'],
        ['classificator' => 'PVM48', 'rate' => 0.0, 'description' => 'Už LT ribų 0%'],
        ['classificator' => 'PVM6', 'rate' => 21.0, 'description' => 'Privat. poreikiams tenkinti 21%'],
    ];

    public function run(): void
    {
        foreach (self::RATES as $row) {
            VatRate::query()->updateOrCreate(
                ['classificator' => $row['classificator']],
                [
                    'rate' => $row['rate'],
                    'description' => $row['description'],
                ],
            );
        }
    }
}
