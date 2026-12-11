<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Re-runs bilingual position backfill for DBs that already had position_en
 * added with only the first-pass EN→LT mapping.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employees', 'position_en')) {
            return;
        }

        // Invoke the same backfill by re-including the add migration class logic
        // via a direct require of the private method through a second pass:
        // simplest reliable approach — update known LT-only rows here.
        $enByLt = [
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
        ];

        $ltByEn = [
            'director' => 'Direktorius',
            'manager' => 'Vadybininkas',
            'chief accountant' => 'Vyriausiasis buhalteris',
        ];

        $rows = DB::table('employees')
            ->select(['id', 'position', 'position_en'])
            ->get();

        foreach ($rows as $row) {
            $lt = trim((string) ($row->position ?? ''));
            $en = trim((string) ($row->position_en ?? ''));

            if ($lt === '' && $en === '') {
                continue;
            }

            if ($en === '' && $lt !== '' && isset($ltByEn[mb_strtolower($lt)])) {
                DB::table('employees')->where('id', $row->id)->update([
                    'position' => $ltByEn[mb_strtolower($lt)],
                    'position_en' => $lt,
                ]);

                continue;
            }

            if ($en === '' && $lt !== '' && isset($enByLt[mb_strtolower($lt)])) {
                DB::table('employees')->where('id', $row->id)->update([
                    'position_en' => $enByLt[mb_strtolower($lt)],
                ]);
            }
        }
    }

    public function down(): void
    {
        //
    }
};
