<?php

use App\Models\DocumentTemplate;
use Illuminate\Database\Migrations\Migration;

/**
 * Annual leave orders use the director's bilingual order wording.
 */
return new class extends Migration
{
    public function up(): void
    {
        DocumentTemplate::syncFromCatalog();
    }

    public function down(): void
    {
        // Annual order fields stay on the leave order template.
    }
};
