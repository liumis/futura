<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bank_statement_imports')) {
            return;
        }

        Schema::table('bank_statement_imports', function (Blueprint $table): void {
            if (! Schema::hasColumn('bank_statement_imports', 'opening_balance')) {
                $table->decimal('opening_balance', 14, 2)->nullable()->after('period_to');
            }
            if (! Schema::hasColumn('bank_statement_imports', 'closing_balance')) {
                $table->decimal('closing_balance', 14, 2)->nullable()->after('opening_balance');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('bank_statement_imports')) {
            return;
        }

        Schema::table('bank_statement_imports', function (Blueprint $table): void {
            if (Schema::hasColumn('bank_statement_imports', 'closing_balance')) {
                $table->dropColumn('closing_balance');
            }
            if (Schema::hasColumn('bank_statement_imports', 'opening_balance')) {
                $table->dropColumn('opening_balance');
            }
        });
    }
};
