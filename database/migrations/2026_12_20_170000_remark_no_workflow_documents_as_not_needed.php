<?php

use App\Services\DocumentNoApprovalNeeded;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        DocumentNoApprovalNeeded::syncAllOpenDocuments();
    }

    public function down(): void
    {
        // Statuses marked from the document type are kept.
    }
};
