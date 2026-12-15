<?php

use App\Services\AutomaticDocumentApproval;
use Illuminate\Database\Migrations\Migration;

/**
 * Imported workbooks and bank-statement copies were marked approved when the
 * file was stored. Nobody confirmed them, so the approved flag comes off.
 */
return new class extends Migration
{
    public function up(): void
    {
        AutomaticDocumentApproval::clear();
    }

    public function down(): void
    {
        // The flag was not a real confirmation, so it is not restored.
    }
};
