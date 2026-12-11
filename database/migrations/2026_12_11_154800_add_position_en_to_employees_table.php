<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Canonical EN ↔ LT pairs (keys lowercased).
     *
     * @var array<string, string>
     */
    private const EN_TO_LT = [
        'director' => 'Direktorius',
        'manager' => 'Vadybininkas',
        'chief accountant' => 'Vyriausiasis buhalteris',
        'accountant' => 'Buhalteris',
        'general manager' => 'Generalinis direktorius',
        'sales manager' => 'Pardavimų vadybininkas',
        'warehouse manager' => 'Sandėlio vadovas',
    ];

    /**
     * Extra LT variants → EN (keys lowercased).
     *
     * @var array<string, string>
     */
    private const LT_TO_EN = [
        'direktorius' => 'Director',
        'direktorė' => 'Director',
        'vadybininkas' => 'Manager',
        'vadybininkė' => 'Manager',
        'vyriausiasis buhalteris' => 'Chief accountant',
        'vyriausioji buhalterė' => 'Chief accountant',
        'vyr. buhalteris' => 'Chief accountant',
        'vyr. buhalterė' => 'Chief accountant',
        'vyr buhalteris' => 'Chief accountant',
        'vyr buhalterė' => 'Chief accountant',
        'buhalteris' => 'Accountant',
        'buhalterė' => 'Accountant',
        'generalinis direktorius' => 'General manager',
        'generalinė direktorė' => 'General manager',
        'pardavimų vadybininkas' => 'Sales manager',
        'pardavimų vadybininkė' => 'Sales manager',
        'sandėlio vadovas' => 'Warehouse manager',
        'sandėlio vadovė' => 'Warehouse manager',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('employees', 'position_en')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->string('position_en')->nullable()->after('position');
            });
        }

        $this->backfillPositions();
    }

    public function down(): void
    {
        if (! Schema::hasColumn('employees', 'position_en')) {
            return;
        }

        $rows = DB::table('employees')
            ->select(['id', 'position', 'position_en'])
            ->get();

        foreach ($rows as $row) {
            $lt = trim((string) ($row->position ?? ''));
            $en = trim((string) ($row->position_en ?? ''));
            $combined = $en !== '' ? $en : $lt;

            DB::table('employees')->where('id', $row->id)->update([
                'position' => $combined !== '' ? $combined : null,
            ]);
        }

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropColumn('position_en');
        });
    }

    private function backfillPositions(): void
    {
        $ltByEn = self::EN_TO_LT;
        $enByLt = self::LT_TO_EN;
        foreach (self::EN_TO_LT as $en => $lt) {
            $enByLt[mb_strtolower($lt)] = self::titleCaseEn($en);
        }

        $rows = DB::table('employees')
            ->select(['id', 'position', 'position_en'])
            ->get();

        foreach ($rows as $row) {
            $lt = trim((string) ($row->position ?? ''));
            $en = trim((string) ($row->position_en ?? ''));

            if ($lt === '' && $en === '') {
                continue;
            }

            // Current position looks like English → split into LT + EN.
            if ($en === '' && $lt !== '' && isset($ltByEn[mb_strtolower($lt)])) {
                DB::table('employees')->where('id', $row->id)->update([
                    'position' => $ltByEn[mb_strtolower($lt)],
                    'position_en' => $lt,
                ]);

                continue;
            }

            // Current position looks like Lithuanian → fill EN.
            if ($en === '' && $lt !== '' && isset($enByLt[mb_strtolower($lt)])) {
                DB::table('employees')->where('id', $row->id)->update([
                    'position_en' => $enByLt[mb_strtolower($lt)],
                ]);
            }
        }
    }

    private static function titleCaseEn(string $value): string
    {
        return match (mb_strtolower($value)) {
            'director' => 'Director',
            'manager' => 'Manager',
            'chief accountant' => 'Chief accountant',
            'accountant' => 'Accountant',
            'general manager' => 'General manager',
            'sales manager' => 'Sales manager',
            'warehouse manager' => 'Warehouse manager',
            default => ucwords($value),
        };
    }
};
