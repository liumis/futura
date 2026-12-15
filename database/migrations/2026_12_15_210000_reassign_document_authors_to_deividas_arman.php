<?php

use App\Models\User;
use App\Services\DocumentAuthorReassignment;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        if (! User::query()->exists()) {
            return;
        }

        DocumentAuthorReassignment::toDeividasArman();
    }

    public function down(): void
    {
        // Authorship is not restored. Liudas was the account that saved the files, not the author.
    }
};
