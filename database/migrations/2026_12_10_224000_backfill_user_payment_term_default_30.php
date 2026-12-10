<?php

use App\Models\Invoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'payment_term')) {
            return;
        }

        DB::table('users')
            ->whereNull('payment_term')
            ->update(['payment_term' => Invoice::DEFAULT_PAYMENT_TERM_DAYS]);
    }

    public function down(): void
    {
        // Keep backfilled values — cannot distinguish original nulls.
    }
};
