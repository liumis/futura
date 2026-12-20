<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('regular_payments') || Schema::hasColumn('regular_payments', 'contact_id')) {
            return;
        }

        Schema::table('regular_payments', function (Blueprint $table): void {
            $table->foreignId('contact_id')
                ->nullable()
                ->after('name')
                ->constrained('contacts')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('regular_payments') || ! Schema::hasColumn('regular_payments', 'contact_id')) {
            return;
        }

        Schema::table('regular_payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('contact_id');
        });
    }
};
