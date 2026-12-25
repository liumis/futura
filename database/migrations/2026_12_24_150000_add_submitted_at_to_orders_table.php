<?php

use App\Services\PendingOrderAutoConfirm;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        if (! Schema::hasColumn('orders', 'submitted_at')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->timestamp('submitted_at')->nullable()->after('order_date');
            });
        }

        app(PendingOrderAutoConfirm::class)->backfillSubmittedAt();
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'submitted_at')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('submitted_at');
        });
    }
};
