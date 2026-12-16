<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('document_relations')) {
            return;
        }

        Schema::create('document_relations', function (Blueprint $table): void {
            $table->foreignId('document_id')->constrained('documents')->cascadeOnDelete();
            $table->foreignId('related_document_id')->constrained('documents')->cascadeOnDelete();

            $table->primary(['document_id', 'related_document_id']);
            $table->index('related_document_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_relations');
    }
};
