<?php

use App\Models\User;
use App\Services\DocumentApproverReassignment;
use Illuminate\Database\Migrations\Migration;

/**
 * Approved-by and the company contact still named the IT account.
 * Record Deividas Arman, the general manager, instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! User::query()->exists()) {
            return;
        }

        DocumentApproverReassignment::toDeividasArman();
    }

    public function down(): void
    {
        // Approvals and company contact are not restored to the IT account.
    }
};
