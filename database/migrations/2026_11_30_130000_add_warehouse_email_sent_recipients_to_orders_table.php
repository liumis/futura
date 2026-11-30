<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->text('warehouse_email_sent_to')->nullable()->after('warehouse_email_sent_at');
            $table->text('warehouse_email_sent_cc')->nullable()->after('warehouse_email_sent_to');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['warehouse_email_sent_to', 'warehouse_email_sent_cc']);
        });
    }
};
