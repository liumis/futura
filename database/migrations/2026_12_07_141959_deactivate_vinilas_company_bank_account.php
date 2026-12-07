<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const VINILAS_IBAN = 'LT807044060008216886';

    public function up(): void
    {
        if (! Schema::hasTable('company_bank_accounts')) {
            return;
        }

        DB::table('company_bank_accounts')
            ->where('iban', self::VINILAS_IBAN)
            ->update([
                'is_active' => false,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('company_bank_accounts')) {
            return;
        }

        DB::table('company_bank_accounts')
            ->where('iban', self::VINILAS_IBAN)
            ->update([
                'is_active' => true,
                'updated_at' => now(),
            ]);
    }
};
