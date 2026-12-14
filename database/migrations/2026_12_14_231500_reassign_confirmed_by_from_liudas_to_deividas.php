<?php

use App\Services\ConfirmedByReassignment;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Confirmed by was recorded as Liudas Markevičius. The company manager is Deividas Arman.
     */
    public function up(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        ConfirmedByReassignment::reassignLiudasToGeneralManager();
    }

    public function down(): void
    {
        // The previous confirmer is not stored separately.
    }
};
