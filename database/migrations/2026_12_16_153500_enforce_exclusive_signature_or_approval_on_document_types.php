<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('document_types', 'signature_required')
            || ! Schema::hasColumn('document_types', 'approval_required')) {
            return;
        }

        // Signature is higher priority than approval — clear approval when both are set.
        DB::table('document_types')
            ->where('signature_required', true)
            ->where('approval_required', true)
            ->update([
                'approval_required' => false,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Irreversible data normalization.
    }
};
