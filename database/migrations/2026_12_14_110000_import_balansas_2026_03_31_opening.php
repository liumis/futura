<?php

use App\Models\User;
use App\Services\OpeningBalanceImporter;
use Illuminate\Database\Migrations\Migration;

/**
 * Replaces the GL-OB-20260331 opening with the closed Balansas 2026-03-31
 * (P&L rolled into 3411) and stores the PDF in Documents.
 * Snapshot PDF: database/data/balansas-2026-03-31.pdf
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        $asOf = '2026-03-31';
        $result = OpeningBalanceImporter::importRows([
            ['code' => '1240', 'name' => 'Kitų įrenginių, prietaisų ir įrankių įsigijimo savikaina', 'amount' => 3002.85],
            ['code' => '1247', 'name' => 'Kitų įrenginių, prietaisų ir įrankių įsigijimo savikainos nusidėvėjimas (-)', 'amount' => -1000.29],
            ['code' => '2040', 'name' => 'Pirktų prekių, skirtų perparduoti, įsigijimo savikaina', 'amount' => 230228.20],
            ['code' => '20401', 'name' => 'Inventorius', 'amount' => 307.00],
            ['code' => '2040G', 'name' => 'Pirktų prekių, skirtų perparduoti, grąžinimo skirtumas', 'amount' => 43.18],
            ['code' => '2080', 'name' => 'Sumokėti avansai tiekėjams', 'amount' => 3830.00],
            ['code' => '2410', 'name' => 'Pirkėjų skolų vertė', 'amount' => 78156.26],
            ['code' => '27101', 'name' => 'SEB AB (5504) EUR', 'amount' => 15266.91],
            ['code' => '27102', 'name' => 'SEB AB (7970) EUR', 'amount' => 9000.85],
            ['code' => '27103', 'name' => 'SEB AB (9371) EUR', 'amount' => 32.94],
            ['code' => '2912', 'name' => 'Ateinančių laikotarpių reklamos sąnaudos', 'amount' => 16504.00],
            ['code' => '3011', 'name' => 'Paprastosios akcijos', 'amount' => 1000.00],
            ['code' => '3411', 'name' => 'Pelno (nuostolių) ataskaitoje pripažintas ataskaitinių metų grynasis pelnas (nuostoliai)', 'amount' => -116549.24],
            ['code' => '4420', 'name' => 'Iš pirkėjų gauti avansai', 'amount' => 159817.00],
            ['code' => '4430', 'name' => 'Skolos tiekėjams už prekes ir paslaugas', 'amount' => 303910.68],
            ['code' => '4480', 'name' => 'Mokėtinas darbo užmokestis', 'amount' => 4069.89],
            ['code' => '4481', 'name' => 'Mokėtinas gyventojų pajamų mokestis', 'amount' => 1282.61],
            ['code' => '4482', 'name' => 'Mokėtinos socialinio draudimo įmokos', 'amount' => 1291.35],
            ['code' => '4492', 'name' => 'Mokėtinas pridėtinės vertės mokestis', 'amount' => 549.61],
        ], $asOf);

        $pdf = database_path('data/balansas-2026-03-31.pdf');
        if (is_file($pdf)) {
            OpeningBalanceImporter::attachSourceDocument($result['invoice_id'], $pdf, $asOf);
        }
    }

    public function down(): void
    {
        // Irreversible data import — re-run app:import-opening-balances with another PDF to replace.
    }
};
