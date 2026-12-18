<?php

use App\Models\User;
use App\Services\AdminOwnershipTransfer;
use Illuminate\Database\Migrations\Migration;

/**
 * Company admin ownership moves from Liudas (IT) to Deividas (general manager).
 * Admin role becomes visible/assignable only to admins in the UI.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! User::query()->exists()) {
            return;
        }

        AdminOwnershipTransfer::transferLiudasAdminToDeividas();
    }

    public function down(): void
    {
        // Ownership and role moves are not automatically reversed.
    }
};
