<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shareholders', function (Blueprint $table): void {
            if (! Schema::hasColumn('shareholders', 'company_code')) {
                $table->string('company_code', 64)->nullable()->after('name');
            }
            if (! Schema::hasColumn('shareholders', 'certificate_number')) {
                $table->string('certificate_number', 64)->nullable()->after('company_code');
            }
            if (! Schema::hasColumn('shareholders', 'share_certificate_document_id')) {
                $table->foreignId('share_certificate_document_id')
                    ->nullable()
                    ->after('bank_account')
                    ->constrained('documents')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('shareholders', function (Blueprint $table): void {
            if (Schema::hasColumn('shareholders', 'share_certificate_document_id')) {
                $table->dropConstrainedForeignId('share_certificate_document_id');
            }
            if (Schema::hasColumn('shareholders', 'certificate_number')) {
                $table->dropColumn('certificate_number');
            }
            if (Schema::hasColumn('shareholders', 'company_code')) {
                $table->dropColumn('company_code');
            }
        });
    }
};
