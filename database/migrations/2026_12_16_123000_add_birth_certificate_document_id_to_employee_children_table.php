<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_children', function (Blueprint $table): void {
            $table->foreignId('birth_certificate_document_id')
                ->nullable()
                ->after('has_disability')
                ->constrained('documents')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employee_children', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('birth_certificate_document_id');
        });
    }
};
