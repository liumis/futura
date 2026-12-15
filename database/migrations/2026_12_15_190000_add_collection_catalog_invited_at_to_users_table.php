<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'collection_catalog_invited_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('collection_catalog_invited_at')->nullable()->after('restrict_collections');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'collection_catalog_invited_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('collection_catalog_invited_at');
        });
    }
};
