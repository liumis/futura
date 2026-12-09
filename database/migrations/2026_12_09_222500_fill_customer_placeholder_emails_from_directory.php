<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Replace @import.futura.local customer login emails with real addresses
 * found in Directory / finance Contacts (where available).
 */
return new class extends Migration
{
    /**
     * placeholder email => real email
     *
     * @var array<string, string>
     */
    private array $replacements = [
        'arielitaliasrls@import.futura.local' => 'info@arielitalia.com',
        'autoleder@import.futura.local' => 'info@autoleder.hu',
        'pedrotavares@import.futura.local' => 'pt@pedrotavarestexteis.pt',
        'hansreinke@import.futura.local' => 'info@karmman.com',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        foreach ($this->replacements as $from => $to) {
            $from = Str::lower($from);
            $to = Str::lower($to);

            $taken = DB::table('users')
                ->whereRaw('LOWER(email) = ?', [$to])
                ->when(Schema::hasColumn('users', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->exists();

            if ($taken) {
                continue;
            }

            $updated = DB::table('users')
                ->whereRaw('LOWER(email) = ?', [$from])
                ->update([
                    'email' => $to,
                    'updated_at' => now(),
                ]);

            if ($updated === 0) {
                continue;
            }

            if (! Schema::hasTable('contacts')) {
                continue;
            }

            if (Schema::hasColumn('contacts', 'company_email')) {
                DB::table('contacts')
                    ->whereRaw('LOWER(company_email) = ?', [$from])
                    ->update([
                        'company_email' => $to,
                        'updated_at' => now(),
                    ]);
            }

            if (Schema::hasColumn('contacts', 'contact_email')) {
                DB::table('contacts')
                    ->whereRaw('LOWER(contact_email) = ?', [$from])
                    ->update([
                        'contact_email' => $to,
                        'updated_at' => now(),
                    ]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        foreach ($this->replacements as $from => $to) {
            $from = Str::lower($from);
            $to = Str::lower($to);

            $taken = DB::table('users')
                ->whereRaw('LOWER(email) = ?', [$from])
                ->when(Schema::hasColumn('users', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->exists();

            if ($taken) {
                continue;
            }

            DB::table('users')
                ->whereRaw('LOWER(email) = ?', [$to])
                ->update([
                    'email' => $from,
                    'updated_at' => now(),
                ]);

            if (! Schema::hasTable('contacts')) {
                continue;
            }

            // Only rows that were dual-placeholder before up (avoid reverting
            // older Contacts that already had the real address, e.g. Hans Reinke #15).
            if (Schema::hasColumn('contacts', 'company_email') && Schema::hasColumn('contacts', 'contact_email')) {
                DB::table('contacts')
                    ->whereRaw('LOWER(company_email) = ?', [$to])
                    ->whereRaw('LOWER(contact_email) = ?', [$to])
                    ->update([
                        'company_email' => $from,
                        'contact_email' => $from,
                        'updated_at' => now(),
                    ]);
            }
        }
    }
};
