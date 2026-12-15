<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documents')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table): void {
            if (! Schema::hasColumn('documents', 'uploaded_on')) {
                $table->date('uploaded_on')->nullable()->after('document_date');
            }

            if (! Schema::hasColumn('documents', 'signature_mark')) {
                $table->string('signature_mark', 32)->nullable()->after('uploaded_on');
            }
        });

        if (Schema::hasColumn('documents', 'uploaded_on')) {
            DB::table('documents')->whereNull('uploaded_on')->update([
                'uploaded_on' => DB::raw('DATE(created_at)'),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('documents')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table): void {
            if (Schema::hasColumn('documents', 'signature_mark')) {
                $table->dropColumn('signature_mark');
            }

            if (Schema::hasColumn('documents', 'uploaded_on')) {
                $table->dropColumn('uploaded_on');
            }
        });
    }
};
