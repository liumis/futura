<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('collections') && ! Schema::hasColumn('collections', 'sharepoint_files')) {
            Schema::table('collections', function (Blueprint $table): void {
                $table->json('sharepoint_files')->nullable()->after('warehouse_note');
            });
        }

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'restrict_collections')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('restrict_collections')->default(false)->after('is_stable_forecast');
            });
        }

        if (! Schema::hasTable('collection_user')) {
            Schema::create('collection_user', function (Blueprint $table): void {
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('collection_id')->constrained()->cascadeOnDelete();
                $table->primary(['user_id', 'collection_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_user');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'restrict_collections')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('restrict_collections');
            });
        }

        if (Schema::hasTable('collections') && Schema::hasColumn('collections', 'sharepoint_files')) {
            Schema::table('collections', function (Blueprint $table): void {
                $table->dropColumn('sharepoint_files');
            });
        }
    }
};
