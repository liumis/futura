<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('bank_statement_transactions', 'dismissed_invoice_suggestion_ids')) {
            return;
        }

        Schema::table('bank_statement_transactions', function (Blueprint $table): void {
            $table->json('dismissed_invoice_suggestion_ids')
                ->nullable()
                ->after('overpayment_refunded');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('bank_statement_transactions', 'dismissed_invoice_suggestion_ids')) {
            return;
        }

        Schema::table('bank_statement_transactions', function (Blueprint $table): void {
            $table->dropColumn('dismissed_invoice_suggestion_ids');
        });
    }
};
