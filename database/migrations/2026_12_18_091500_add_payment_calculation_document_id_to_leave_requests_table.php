<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('leave_requests')) {
            return;
        }

        if (! Schema::hasColumn('leave_requests', 'payment_calculation_document_id')) {
            Schema::table('leave_requests', function (Blueprint $table): void {
                $table->foreignId('payment_calculation_document_id')
                    ->nullable()
                    ->after('order_document_id')
                    ->constrained('documents')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('leave_requests')) {
            return;
        }

        if (Schema::hasColumn('leave_requests', 'payment_calculation_document_id')) {
            Schema::table('leave_requests', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('payment_calculation_document_id');
            });
        }
    }
};
