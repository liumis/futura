<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cargos') || Schema::hasColumn('cargos', 'related_documents')) {
            return;
        }

        Schema::table('cargos', function (Blueprint $table): void {
            $table->json('related_documents')->nullable()->after('customs_documents');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('cargos') || ! Schema::hasColumn('cargos', 'related_documents')) {
            return;
        }

        Schema::table('cargos', function (Blueprint $table): void {
            $table->dropColumn('related_documents');
        });
    }
};
