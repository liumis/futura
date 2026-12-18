<?php

use App\Models\DocumentTemplate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        DocumentTemplate::syncFromCatalog();
    }

    public function down(): void
    {
        // Keep wording edits; do not drop templates on rollback.
    }
};
