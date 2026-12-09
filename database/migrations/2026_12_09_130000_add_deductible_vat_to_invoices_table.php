<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->decimal('deductible_vat', 12, 2)
                ->nullable()
                ->after('vat');
        });

        // Default = invoice VAT (nullable so older rows stay in sync via model accessor until edited).
        DB::table('invoices')->update([
            'deductible_vat' => DB::raw('vat'),
        ]);
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('deductible_vat');
        });
    }
};
