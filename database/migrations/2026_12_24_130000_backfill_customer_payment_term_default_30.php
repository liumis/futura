<?php

use App\Services\DefaultCustomerPaymentTerm;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'payment_term')) {
            return;
        }

        app(DefaultCustomerPaymentTerm::class)->apply();
    }

    public function down(): void
    {
        // Keep backfilled values — cannot distinguish original nulls.
    }
};
