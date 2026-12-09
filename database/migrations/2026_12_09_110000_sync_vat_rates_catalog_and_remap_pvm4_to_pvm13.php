<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Canonical PVM/VAT catalog (matches Financial options → PVM/VAT).
     *
     * @var list<array{classificator: string, rate: float|null, description: string}>
     */
    private const CATALOG = [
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

    public function up(): void
    {
        if (! Schema::hasTable('vat_rates')) {
            return;
        }

        $now = now();

        foreach (self::CATALOG as $row) {
            $existing = DB::table('vat_rates')
                ->where('classificator', $row['classificator'])
                ->first();

            if ($existing !== null) {
                DB::table('vat_rates')
                    ->where('id', $existing->id)
                    ->update([
                        'rate' => $row['rate'],
                        'description' => $row['description'],
                        'updated_at' => $now,
                    ]);

                continue;
            }

            DB::table('vat_rates')->insert([
                'classificator' => $row['classificator'],
                'rate' => $row['rate'],
                'description' => $row['description'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $pvm13Id = DB::table('vat_rates')->where('classificator', 'PVM13')->value('id');
        $pvm4Id = DB::table('vat_rates')->where('classificator', 'PVM4')->value('id');

        if ($pvm13Id !== null && $pvm4Id !== null) {
            if (Schema::hasTable('users') && Schema::hasColumn('users', 'vat_rate_id')) {
                DB::table('users')
                    ->where('vat_rate_id', $pvm4Id)
                    ->update(['vat_rate_id' => $pvm13Id, 'updated_at' => $now]);
            }

            if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'vat_rate_id')) {
                DB::table('invoices')
                    ->where('vat_rate_id', $pvm4Id)
                    ->update(['vat_rate_id' => $pvm13Id, 'updated_at' => $now]);
            }
        }

        $allowed = array_column(self::CATALOG, 'classificator');
        $obsoleteIds = DB::table('vat_rates')
            ->whereNotIn('classificator', $allowed)
            ->pluck('id')
            ->all();

        if ($obsoleteIds === []) {
            return;
        }

        $fallbackId = $pvm13Id
            ?? DB::table('vat_rates')->where('classificator', 'PVM1')->value('id');

        if ($fallbackId !== null) {
            if (Schema::hasTable('users') && Schema::hasColumn('users', 'vat_rate_id')) {
                DB::table('users')
                    ->whereIn('vat_rate_id', $obsoleteIds)
                    ->update(['vat_rate_id' => $fallbackId, 'updated_at' => $now]);
            }

            if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'vat_rate_id')) {
                DB::table('invoices')
                    ->whereIn('vat_rate_id', $obsoleteIds)
                    ->update(['vat_rate_id' => $fallbackId, 'updated_at' => $now]);
            }
        } else {
            if (Schema::hasTable('users') && Schema::hasColumn('users', 'vat_rate_id')) {
                DB::table('users')
                    ->whereIn('vat_rate_id', $obsoleteIds)
                    ->update(['vat_rate_id' => null, 'updated_at' => $now]);
            }

            if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'vat_rate_id')) {
                DB::table('invoices')
                    ->whereIn('vat_rate_id', $obsoleteIds)
                    ->update(['vat_rate_id' => null, 'updated_at' => $now]);
            }
        }

        DB::table('vat_rates')->whereIn('id', $obsoleteIds)->delete();
    }

    public function down(): void
    {
        // Irreversible data sync — catalog replace + PVM4→PVM13 remap.
    }
};
