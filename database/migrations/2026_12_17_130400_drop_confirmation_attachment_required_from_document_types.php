<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_types')) {
            return;
        }

        if (Schema::hasColumn('document_types', 'confirmation_attachment_required')) {
            Schema::table('document_types', function (Blueprint $table): void {
                $table->dropColumn('confirmation_attachment_required');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('document_types')) {
            return;
        }

        if (! Schema::hasColumn('document_types', 'confirmation_attachment_required')) {
            Schema::table('document_types', function (Blueprint $table): void {
                $table->boolean('confirmation_attachment_required')
                    ->default(false)
                    ->after('periodical_signature_months');
            });
        }
    }
};
